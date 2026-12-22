<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Backend\Redis;

/** Runs one Lua script atomically. Implement it to use a Redis client other than ext-redis. */
interface RedisClientInterface
{
    /**
     * @param list<string> $keys
     * @param list<string> $arguments
     */
    public function evaluate(string $script, array $keys, array $arguments): mixed;
}
