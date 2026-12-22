<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Codec;

use GouveaTech\Encryption\Contract\DecryptorInterface;
use GouveaTech\Encryption\Contract\EncryptorInterface;
use GouveaTech\Encryption\EncryptionContext;
use GouveaTech\Session\Contract\SessionPayloadCodecInterface;
use GouveaTech\Session\Exception\SessionCodecException;
use GouveaTech\Session\Storage\Distributed\SessionPayloadContext;
use Throwable;

/**
 * Encrypts payloads with gouveatech/encryption (optional dependency). Each payload is bound to its
 * application, tenant and storage key, so a stored payload cannot be read under another tenant or copied
 * into another session record. Key rotation follows the configured key provider: payloads written with an
 * older key stay readable while that key is available and are rewritten with the active key on the next write.
 */
final class EncryptedPayloadCodec implements SessionPayloadCodecInterface
{
    public const PURPOSE = 'gouveatech.session';
    private const PREFIX = 'gte1:';

    public function __construct(
        private readonly EncryptorInterface&DecryptorInterface $cipher,
        private readonly SessionPayloadCodecInterface $inner = new SerializedPayloadCodec(),
    ) {
    }

    public function encode(array $attributes, SessionPayloadContext $context): string
    {
        $plaintext = $this->inner->encode($attributes, $context);
        try {
            return self::PREFIX . $this->cipher->encrypt($plaintext, self::context($context))->toString();
        } catch (Throwable) {
            throw new SessionCodecException('The session payload could not be encrypted.');
        }
    }

    public function decode(string $payload, SessionPayloadContext $context): array
    {
        if (!str_starts_with($payload, self::PREFIX)) {
            throw new SessionCodecException('The session payload is not encrypted.');
        }
        try {
            $plaintext = $this->cipher->decrypt(substr($payload, strlen(self::PREFIX)), self::context($context));
        } catch (Throwable) {
            throw new SessionCodecException('The session payload could not be decrypted or authenticated.');
        }

        return $this->inner->decode($plaintext, $context);
    }

    private static function context(SessionPayloadContext $context): EncryptionContext
    {
        return EncryptionContext::for(self::PURPOSE, $context->namespace->tenant, [
            'application' => $context->namespace->application,
            'record' => $context->storageKey,
        ]);
    }
}
