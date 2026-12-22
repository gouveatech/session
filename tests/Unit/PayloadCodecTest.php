<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Unit;

use GouveaTech\Encryption\Algorithm;
use GouveaTech\Encryption\Cipher;
use GouveaTech\Encryption\EncryptionKey;
use GouveaTech\Encryption\KeyId;
use GouveaTech\Encryption\Keyring;
use GouveaTech\Session\Exception\SessionCodecException;
use GouveaTech\Session\Storage\Codec\EncryptedPayloadCodec;
use GouveaTech\Session\Storage\Codec\SerializedPayloadCodec;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;
use GouveaTech\Session\Storage\Distributed\SessionPayloadContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PayloadCodecTest extends TestCase
{
    public function testSerializedCodecRoundTripsWithoutLosingTypes(): void
    {
        $attributes = ['float' => 1.0, 'int' => 1, 'binary' => "\x00\xFF", 'list' => [0.5, null, false], '_meta' => ['k' => 'v']];
        $codec = new SerializedPayloadCodec();
        self::assertSame($attributes, $codec->decode($codec->encode($attributes, self::context()), self::context()));
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function unstorableAttributes(): iterable
    {
        yield 'object' => [['user' => new \stdClass()]];
        yield 'closure' => [['callback' => static fn (): int => 1]];
        yield 'nested object' => [['data' => ['inner' => new \ArrayObject()]]];
        yield 'infinite float' => [['score' => INF]];
        yield 'integer key' => [[5 => 'numeric name']];
        yield 'invalid name' => [['bad name' => 'x']];
        yield 'resource-like depth' => [['deep' => self::nest(20)]];
    }

    /** @param array<array-key, mixed> $attributes */
    #[DataProvider('unstorableAttributes')]
    public function testSerializedCodecRefusesUnstorableAttributes(array $attributes): void
    {
        $this->expectException(SessionCodecException::class);
        /** @phpstan-ignore argument.type (deliberately invalid attribute map) */
        (new SerializedPayloadCodec())->encode($attributes, self::context());
    }

    /** @return iterable<string, array{string}> */
    public static function hostilePayloads(): iterable
    {
        yield 'object injection' => ['gts1:O:8:"stdClass":0:{}'];
        yield 'nested object injection' => ['gts1:a:1:{s:4:"user";O:11:"ArrayObject":0:{}}'];
        yield 'custom serializable' => ['gts1:a:1:{s:1:"x";C:11:"ArrayObject":21:{x:i:0;a:0:{};m:a:0:{}}}'];
        yield 'enum' => ['gts1:a:1:{s:1:"x";E:7:"Foo:Bar";}'];
        yield 'truncated' => ['gts1:a:1:{s:4:"user";s:10:"short";}'];
        yield 'not an array' => ['gts1:s:5:"hello";'];
        yield 'false' => ['gts1:b:0;'];
        yield 'integer keys' => ['gts1:a:1:{i:0;s:1:"x";}'];
        yield 'no prefix' => ['a:0:{}'];
        yield 'empty' => [''];
        yield 'depth bomb' => ['gts1:' . str_repeat('a:1:{i:0;', 100) . 'N;' . str_repeat('}', 100)];
    }

    #[DataProvider('hostilePayloads')]
    public function testSerializedCodecNeverInstantiatesOrTrustsHostilePayloads(string $payload): void
    {
        $this->expectException(SessionCodecException::class);
        (new SerializedPayloadCodec())->decode($payload, self::context());
    }

    public function testEncryptedCodecRoundTripsAndHidesTheAttributes(): void
    {
        $codec = new EncryptedPayloadCodec(self::cipher(self::keyring('k1')));
        $payload = $codec->encode(['email' => 'ana@example.test'], self::context());

        self::assertStringStartsWith('gte1:', $payload);
        self::assertStringNotContainsString('ana@example.test', $payload);
        self::assertSame(['email' => 'ana@example.test'], $codec->decode($payload, self::context()));
    }

    public function testEncryptedPayloadCannotMoveToAnotherTenantApplicationOrRecord(): void
    {
        $codec = new EncryptedPayloadCodec(self::cipher(self::keyring('k1')));
        $payload = $codec->encode(['role' => 'admin'], self::context());
        $elsewhere = [
            new SessionPayloadContext(new SessionNamespace('app', 'tenant-b'), str_repeat('a', 64)),
            new SessionPayloadContext(new SessionNamespace('other', 'tenant-a'), str_repeat('a', 64)),
            new SessionPayloadContext(new SessionNamespace('app'), str_repeat('a', 64)),
            new SessionPayloadContext(new SessionNamespace('app', 'tenant-a'), str_repeat('b', 64)),
        ];
        foreach ($elsewhere as $context) {
            try {
                $codec->decode($payload, $context);
                self::fail('A payload must not decrypt outside its own record.');
            } catch (SessionCodecException) {
            }
        }
        self::assertSame(['role' => 'admin'], $codec->decode($payload, self::context()));
    }

    public function testTamperedOrUnencryptedPayloadsAreRejected(): void
    {
        $codec = new EncryptedPayloadCodec(self::cipher(self::keyring('k1')));
        $payload = $codec->encode(['role' => 'user'], self::context());
        $tampered = substr($payload, 0, -2) . (substr($payload, -2) === 'AA' ? 'AB' : 'AA');
        $rejected = 0;
        foreach ([$tampered, 'gte1:garbage', (new SerializedPayloadCodec())->encode(['role' => 'admin'], self::context())] as $candidate) {
            try {
                $codec->decode($candidate, self::context());
                self::fail('Only authentic encrypted payloads may be decoded.');
            } catch (SessionCodecException) {
                $rejected++;
            }
        }
        self::assertSame(3, $rejected);
    }

    public function testKeyRotationKeepsOlderPayloadsReadableUntilTheKeyIsRevoked(): void
    {
        $old = self::keyring('k1');
        $payload = (new EncryptedPayloadCodec(self::cipher($old)))->encode(['user' => 7], self::context());
        $rotated = $old->rotate(EncryptionKey::generate(KeyId::fromString('k2')));

        $codec = new EncryptedPayloadCodec(self::cipher($rotated));
        self::assertSame(['user' => 7], $codec->decode($payload, self::context()));
        $rewritten = $codec->encode(['user' => 7], self::context());
        self::assertNotSame($payload, $rewritten);

        $revoked = new EncryptedPayloadCodec(self::cipher($rotated->revoke(KeyId::fromString('k1'))));
        self::assertSame(['user' => 7], $revoked->decode($rewritten, self::context()));
        $this->expectException(SessionCodecException::class);
        $revoked->decode($payload, self::context());
    }

    private static function context(): SessionPayloadContext
    {
        return new SessionPayloadContext(new SessionNamespace('app', 'tenant-a'), str_repeat('a', 64));
    }

    private static function keyring(string $id): Keyring
    {
        return new Keyring(EncryptionKey::generate(KeyId::fromString($id)));
    }

    private static function cipher(Keyring $keys): Cipher
    {
        $algorithm = Algorithm::XChaCha20Poly1305->isAvailable() ? Algorithm::XChaCha20Poly1305 : Algorithm::Aes256Gcm;

        return new Cipher($keys, $algorithm);
    }

    /** @return array<mixed> */
    private static function nest(int $depth): array
    {
        $value = [];
        for ($i = 0; $i < $depth; $i++) {
            $value = [$value];
        }

        return $value;
    }
}
