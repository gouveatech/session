<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Distributed;

use GouveaTech\Session\Contract\SessionBackendInterface;
use GouveaTech\Session\Storage\Backend\RedisSessionBackend;
use GouveaTech\Session\Tests\Support\BackendFactory;

/** Runs against a disposable Redis server (CI service container) named by GT_SESSION_REDIS_HOST. */
final class RedisBackendTest extends DistributedBackendTestCase
{
    private string $prefix = '';

    protected function spec(): array
    {
        return [
            'type' => 'redis',
            'host' => (string) ServerEnvironment::value('GT_SESSION_REDIS_HOST'),
            'port' => (int) (ServerEnvironment::value('GT_SESSION_REDIS_PORT') ?? '6379'),
            'prefix' => $this->prefix,
        ];
    }

    protected function setUp(): void
    {
        ServerEnvironment::requireOrSkip($this, 'REDIS', 'GT_SESSION_REDIS_HOST', 'redis');
        $this->prefix = 'gt-test-' . bin2hex(random_bytes(4)) . ':';
        parent::setUp();
    }

    protected function supportsGarbageCollection(): bool
    {
        return false;
    }

    protected function prepareStorage(): void
    {
    }

    protected function cleanupStorage(): void
    {
        $redis = $this->client();
        $keys = $redis->keys($this->prefix . '*');
        if (is_array($keys) && $keys !== []) {
            $redis->del($keys);
        }
    }

    protected function unavailableBackend(): SessionBackendInterface
    {
        // A client that never connected: phpredis reconnects on its own after close(), so a closed client
        // would not simulate an outage.
        return new RedisSessionBackend(new \Redis(), $this->prefix);
    }

    public function testRecordsCarryARedisExpiryAndUnwrittenRecordsExpireWithTheirLease(): void
    {
        $id = $this->seedSession(['value' => 'ttl']);
        $redis = $this->client();
        $keys = $redis->keys($this->prefix . '*');
        self::assertIsArray($keys);
        self::assertCount(1, $keys);
        $ttl = $redis->pttl($keys[0]);
        self::assertIsInt($ttl);
        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(($this->configuration->idleTimeoutSeconds + 60) * 1000, $ttl);
        self::assertSame('ttl', $this->read($id, 'value'));
    }

    private function client(): \Redis
    {
        $redis = new \Redis();
        $host = (string) ServerEnvironment::value('GT_SESSION_REDIS_HOST');
        BackendFactory::assertLocalHost($host);
        $redis->connect($host, (int) (ServerEnvironment::value('GT_SESSION_REDIS_PORT') ?? '6379'), 2.0);

        return $redis;
    }
}
