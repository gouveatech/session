<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Unit;

use Fiber;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Session\Exception\SessionConfigurationException;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Integration\Multitenant\TenantSessionNamespace;
use GouveaTech\Session\Storage\Backend\Redis\PhpRedisClient;
use GouveaTech\Session\Storage\Backend\RedisSessionBackend;
use PHPUnit\Framework\TestCase;

final class AdaptersTest extends TestCase
{
    public function testTenantResolverFailsClosedWithoutATenantUnlessAllowed(): void
    {
        $scope = new TenantScope();
        $strict = TenantSessionNamespace::resolver($scope, 'crm');
        try {
            $strict();
            self::fail('A session without a tenant must not open when a tenant is required.');
        } catch (SessionStateException) {
        }

        $lenient = TenantSessionNamespace::resolver($scope, 'crm', allowWithoutTenant: true);
        self::assertNull($lenient()->tenant);
    }

    public function testTenantResolverUsesTheTenantOfEachExecutionIncludingFibers(): void
    {
        $scope = new TenantScope();
        $resolver = TenantSessionNamespace::resolver($scope, 'crm');
        $acme = new TenantContext(new Tenant(TenantId::fromText('acme')));
        $globex = new TenantContext(new Tenant(TenantId::fromInteger(42)));

        $inFiber = null;
        $fiber = new Fiber(function () use ($scope, $globex, $resolver, &$inFiber): void {
            $scope->run($globex, function () use ($resolver, &$inFiber): void {
                Fiber::suspend();
                $inFiber = $resolver()->tenant;
            });
        });
        $fiber->start();
        $outer = $scope->run($acme, static fn (): ?string => $resolver()->tenant);
        $fiber->resume();

        self::assertSame('text:acme', $outer);
        self::assertSame('integer:42', $inFiber);
        self::assertNotSame(
            (new \GouveaTech\Session\Storage\Distributed\SessionNamespace('crm', $outer))->storageKey(str_repeat('a', 64)),
            (new \GouveaTech\Session\Storage\Distributed\SessionNamespace('crm', $inFiber))->storageKey(str_repeat('a', 64)),
        );
    }

    public function testLongTenantIdentifiersAreHashedIntoAValidNamespace(): void
    {
        $scope = new TenantScope();
        $resolver = TenantSessionNamespace::resolver($scope, 'crm');
        $long = new TenantContext(new Tenant(TenantId::fromText(str_repeat('t', 128))));
        $tenant = $scope->run($long, static fn (): ?string => $resolver()->tenant);

        self::assertIsString($tenant);
        self::assertStringStartsWith('sha256:', $tenant);
    }

    public function testPhpRedisClientReportsScriptErrorsInsteadOfReturningFalse(): void
    {
        $redis = new class () {
            public ?string $error = null;

            /** @param list<string> $arguments */
            public function eval(string $script, array $arguments, int $keys): mixed
            {
                $this->error = 'ERR script failed';

                return false;
            }

            public function getLastError(): ?string
            {
                return $this->error;
            }

            public function clearLastError(): bool
            {
                $this->error = null;

                return true;
            }
        };

        $this->expectException(SessionStorageException::class);
        (new PhpRedisClient($redis))->evaluate('return 1', ['k'], []);
    }

    public function testRedisAdaptersRefuseUnsuitableClientsPrefixesAndKeys(): void
    {
        try {
            new PhpRedisClient(new \stdClass());
            self::fail('A client without eval support is refused.');
        } catch (SessionConfigurationException) {
        }
        try {
            new RedisSessionBackend(new \stdClass(), 'prefix');
            self::fail('An unsuitable client is refused.');
        } catch (SessionConfigurationException) {
        }

        $client = new class () implements \GouveaTech\Session\Storage\Backend\Redis\RedisClientInterface {
            public function evaluate(string $script, array $keys, array $arguments): mixed
            {
                return 0;
            }
        };
        foreach (['', 'has space', "new\nline", str_repeat('p', 65)] as $prefix) {
            try {
                new RedisSessionBackend($client, $prefix);
                self::fail('Invalid prefix accepted: ' . $prefix);
            } catch (SessionConfigurationException) {
            }
        }

        $this->expectException(SessionStorageException::class);
        (new RedisSessionBackend($client))->delete('*');
    }

    public function testRedisBackendRejectsMalformedScriptResults(): void
    {
        $client = new class () implements \GouveaTech\Session\Storage\Backend\Redis\RedisClientInterface {
            public function evaluate(string $script, array $keys, array $arguments): mixed
            {
                return [2, 'payload', 'not-a-version'];
            }
        };

        $this->expectException(SessionStorageException::class);
        (new RedisSessionBackend($client))->lock(str_repeat('a', 64), str_repeat('b', 32), 1, 2);
    }
}
