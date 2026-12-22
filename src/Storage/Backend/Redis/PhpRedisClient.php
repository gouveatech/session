<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Backend\Redis;

use GouveaTech\Session\Exception\SessionConfigurationException;
use GouveaTech\Session\Exception\SessionStorageException;

/** Adapter for the ext-redis (phpredis) client. A script error is reported by throwing, never as a result. */
final class PhpRedisClient implements RedisClientInterface
{
    public function __construct(private readonly object $redis)
    {
        foreach (['eval', 'getLastError', 'clearLastError'] as $method) {
            if (!method_exists($redis, $method)) {
                throw new SessionConfigurationException('The Redis client must be an ext-redis compatible client.');
            }
        }
    }

    public function evaluate(string $script, array $keys, array $arguments): mixed
    {
        $this->call('clearLastError');
        $result = $this->call('eval', $script, [...$keys, ...$arguments], count($keys));
        if ($result === false && is_string($this->call('getLastError'))) {
            throw new SessionStorageException('The Redis session script failed.');
        }

        return $result;
    }

    private function call(string $method, mixed ...$arguments): mixed
    {
        $callable = [$this->redis, $method];
        if (!is_callable($callable)) {
            throw new SessionStorageException('The Redis client no longer supports a required operation.');
        }

        return $callable(...$arguments);
    }
}
