<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Unit;

use GouveaTech\Session\Clock\SystemClock;
use GouveaTech\Session\Exception\SessionConfigurationException;
use GouveaTech\Session\Storage\Backend\PdoSessionSchema;
use GouveaTech\Session\Storage\Distributed\DistributedSessionOptions;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DistributedValuesTest extends TestCase
{
    public function testStorageKeysDifferPerApplicationAndTenantAndNeverContainTheIdentifier(): void
    {
        $id = str_repeat('ab', 32);
        $keys = [
            (new SessionNamespace('app'))->storageKey($id),
            (new SessionNamespace('app', 'tenant'))->storageKey($id),
            (new SessionNamespace('app', 'other'))->storageKey($id),
            (new SessionNamespace('other', 'tenant'))->storageKey($id),
        ];
        self::assertCount(4, array_unique($keys));
        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $key);
            self::assertStringNotContainsString($id, $key);
        }
        self::assertSame($keys[1], (new SessionNamespace('app'))->withTenant('tenant')->storageKey($id));
    }

    public function testCanonicalEncodingIsUnambiguous(): void
    {
        self::assertNotSame(
            (new SessionNamespace('a:b', 'c'))->canonical(),
            (new SessionNamespace('a', 'b:c'))->canonical(),
        );
        self::assertNotSame((new SessionNamespace('app'))->canonical(), (new SessionNamespace('app', 'n'))->canonical());
        self::assertTrue((new SessionNamespace('app', 't'))->equals(new SessionNamespace('app', 't')));
        self::assertFalse((new SessionNamespace('app', 't'))->equals(new SessionNamespace('app')));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function invalidNamespaces(): iterable
    {
        yield 'empty application' => ['', null];
        yield 'slash' => ['app/other', null];
        yield 'newline' => ["app\n", null];
        yield 'too long' => [str_repeat('a', 129), null];
        yield 'empty tenant' => ['app', ''];
        yield 'tenant space' => ['app', 'acme corp'];
        yield 'tenant nul' => ['app', "acme\0"];
    }

    #[DataProvider('invalidNamespaces')]
    public function testRejectsInvalidNamespaces(string $application, ?string $tenant): void
    {
        $this->expectException(SessionConfigurationException::class);
        new SessionNamespace($application, $tenant);
    }

    /** @return iterable<string, array{array<string, int>}> */
    public static function invalidOptions(): iterable
    {
        yield 'tiny lease' => [['lockTtlMilliseconds' => 99]];
        yield 'huge lease' => [['lockTtlMilliseconds' => 600_001]];
        yield 'negative wait' => [['lockWaitMilliseconds' => -1]];
        yield 'huge wait' => [['lockWaitMilliseconds' => 120_001]];
        yield 'zero retry' => [['retryIntervalMilliseconds' => 0]];
        yield 'small payload' => [['maxPayloadBytes' => 1_023]];
        yield 'huge payload' => [['maxPayloadBytes' => 16_777_217]];
        yield 'negative margin' => [['expiryMarginSeconds' => -1]];
    }

    /** @param array<string, int> $arguments */
    #[DataProvider('invalidOptions')]
    public function testRejectsUnsafeOptions(array $arguments): void
    {
        $this->expectException(SessionConfigurationException::class);
        new DistributedSessionOptions(...$arguments);
    }

    public function testDefaultsAreBounded(): void
    {
        $options = new DistributedSessionOptions();
        self::assertSame(30_000, $options->lockTtlMilliseconds);
        self::assertSame(10_000, $options->lockWaitMilliseconds);
        self::assertSame(262_144, $options->maxPayloadBytes);
    }

    /** @return iterable<string, array{string}> */
    public static function hostileTableNames(): iterable
    {
        yield 'injection' => ['sessions; DROP TABLE users'];
        yield 'quote' => ['sessions"'];
        yield 'schema' => ['public.sessions'];
        yield 'uppercase' => ['Sessions'];
        yield 'leading digit' => ['1sessions'];
        yield 'too long' => [str_repeat('s', 49)];
        yield 'empty' => [''];
    }

    #[DataProvider('hostileTableNames')]
    public function testTableNamesAreValidatedBeforeAnySqlIsBuilt(string $table): void
    {
        $this->expectException(SessionConfigurationException::class);
        PdoSessionSchema::statements('sqlite', $table);
    }

    public function testSchemaExistsForEachSupportedDriverAndIndexesExpiry(): void
    {
        foreach (['mysql', 'pgsql', 'sqlite'] as $driver) {
            $sql = implode("\n", PdoSessionSchema::statements($driver, 'app_sessions'));
            self::assertStringContainsString('CREATE TABLE app_sessions', $sql);
            self::assertStringContainsString('app_sessions_expires_at', $sql);
            self::assertStringContainsString('lock_owner', $sql);
        }
        $this->expectException(SessionConfigurationException::class);
        PdoSessionSchema::statements('sqlsrv');
    }

    public function testSystemClockReportsConsistentSecondsAndMilliseconds(): void
    {
        $clock = new SystemClock();
        $milliseconds = $clock->nowMilliseconds();
        self::assertEqualsWithDelta($clock->now(), intdiv($milliseconds, 1000), 1);
    }
}
