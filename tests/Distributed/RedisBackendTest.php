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

    /**
     * A real outage: the server stops answering (CLIENT PAUSE) and the backend's client gives up after a short
     * read timeout. A closed or never-connected phpredis client would not do: phpredis reconnects on its own,
     * and an unconnected client connects lazily to 127.0.0.1:6379, which is the test server in CI.
     */
    protected function unavailableBackend(): SessionBackendInterface
    {
        $redis = new \Redis();
        $redis->connect($this->host(), $this->port(), 2.0, null, 0, 0.2);
        $this->client()->rawCommand('CLIENT', 'PAUSE', '1500', 'ALL');

        return new RedisSessionBackend($redis, $this->prefix);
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
        $redis->connect($this->host(), $this->port(), 2.0);

        return $redis;
    }

    private function host(): string
    {
        $host = (string) ServerEnvironment::value('GT_SESSION_REDIS_HOST');
        BackendFactory::assertLocalHost($host);

        return $host;
    }

    private function port(): int
    {
        return (int) (ServerEnvironment::value('GT_SESSION_REDIS_PORT') ?? '6379');
    }
}
