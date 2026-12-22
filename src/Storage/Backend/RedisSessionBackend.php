<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Backend;

use GouveaTech\Session\Contract\SessionBackendInterface;
use GouveaTech\Session\Exception\SessionConfigurationException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Storage\Backend\Redis\PhpRedisClient;
use GouveaTech\Session\Storage\Backend\Redis\RedisClientInterface;
use GouveaTech\Session\Storage\Distributed\LockAttempt;

/**
 * Session records in Redis. Each record is one hash holding the payload, version, expiry and lock, and each
 * operation is one Lua script on that single key, so it is atomic and works with Redis Cluster. Redis expires
 * records by itself; collectGarbage() has nothing to do. Requires Redis 4 or later.
 */
final class RedisSessionBackend implements SessionBackendInterface
{
    public const DEFAULT_PREFIX = 'gouveatech:session:';

    private const LOCK = <<<'LUA'
local v = redis.call('HMGET', KEYS[1], 'version', 'expires_at', 'lock_owner', 'lock_expires_at', 'payload')
if not v[1] then return {0} end
local now = tonumber(ARGV[2])
local owner = v[3]
local leaseEnd = tonumber(v[4]) or 0
if owner and owner ~= '' and leaseEnd > now then return {1} end
local expires = tonumber(v[2]) or 0
if (tonumber(v[1]) or 0) < 1 or expires <= now then return {0} end
redis.call('HSET', KEYS[1], 'lock_owner', ARGV[1], 'lock_expires_at', ARGV[3])
redis.call('PEXPIRE', KEYS[1], string.format('%.0f', math.max(expires, tonumber(ARGV[3])) - now))
return {2, v[5] or '', v[1]}
LUA;

    private const CREATE = <<<'LUA'
if redis.call('EXISTS', KEYS[1]) == 1 then return 0 end
redis.call('HSET', KEYS[1], 'version', '0', 'payload', '', 'expires_at', ARGV[2], 'lock_owner', ARGV[1], 'lock_expires_at', ARGV[2])
redis.call('PEXPIRE', KEYS[1], ARGV[3])
return 1
LUA;

    private const RENEW = <<<'LUA'
local v = redis.call('HMGET', KEYS[1], 'lock_owner', 'expires_at', 'lock_expires_at')
if v[1] ~= ARGV[1] or (tonumber(v[3]) or 0) <= tonumber(ARGV[3]) then return 0 end
redis.call('HSET', KEYS[1], 'lock_expires_at', ARGV[2])
local ttl = math.max(tonumber(v[2]) or 0, tonumber(ARGV[2])) - tonumber(ARGV[3])
if ttl > 0 then redis.call('PEXPIRE', KEYS[1], string.format('%.0f', ttl)) end
return 1
LUA;

    private const WRITE = <<<'LUA'
local v = redis.call('HMGET', KEYS[1], 'lock_owner', 'version', 'lock_expires_at')
if v[1] ~= ARGV[1] or v[2] ~= ARGV[2] or (tonumber(v[3]) or 0) <= tonumber(ARGV[5]) then return 0 end
redis.call('HSET', KEYS[1], 'payload', ARGV[3], 'version', string.format('%.0f', tonumber(v[2]) + 1), 'expires_at', ARGV[4], 'lock_owner', '', 'lock_expires_at', '0')
redis.call('PEXPIRE', KEYS[1], ARGV[6])
return 1
LUA;

    private const RELEASE = <<<'LUA'
local v = redis.call('HMGET', KEYS[1], 'lock_owner', 'version')
if v[1] ~= ARGV[1] then return 0 end
if v[2] == '0' then redis.call('DEL', KEYS[1]) else redis.call('HSET', KEYS[1], 'lock_owner', '', 'lock_expires_at', '0') end
return 1
LUA;

    private const DELETE = "return redis.call('DEL', KEYS[1])";

    private readonly RedisClientInterface $client;

    /** @param RedisClientInterface|object $client a RedisClientInterface, or an ext-redis client wrapped automatically */
    public function __construct(object $client, private readonly string $prefix = self::DEFAULT_PREFIX)
    {
        if (preg_match('/\A[A-Za-z0-9:_.{}-]{1,64}\z/D', $prefix) !== 1) {
            throw new SessionConfigurationException('The Redis session key prefix is invalid.');
        }
        $this->client = $client instanceof RedisClientInterface ? $client : new PhpRedisClient($client);
    }

    public function lock(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): LockAttempt
    {
        $result = $this->client->evaluate(
            self::LOCK,
            [$this->key($key)],
            [$owner, (string) $nowMilliseconds, (string) $lockExpiresAtMilliseconds],
        );
        if (!is_array($result) || !isset($result[0]) || !is_int($result[0])) {
            throw new SessionStorageException('The Redis session lock returned an unexpected result.');
        }

        return match ($result[0]) {
            0 => LockAttempt::missing(),
            1 => LockAttempt::busy(),
            2 => LockAttempt::locked(self::text($result[1] ?? null), self::integer($result[2] ?? null)),
            default => throw new SessionStorageException('The Redis session lock returned an unexpected result.'),
        };
    }

    public function create(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): void
    {
        $created = $this->client->evaluate(
            self::CREATE,
            [$this->key($key)],
            [$owner, (string) $lockExpiresAtMilliseconds, (string) self::ttl($lockExpiresAtMilliseconds, $nowMilliseconds)],
        );
        if ($created !== 1) {
            throw new SessionStorageException('The session record could not be created.');
        }
    }

    public function renew(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): bool
    {
        return $this->client->evaluate(
            self::RENEW,
            [$this->key($key)],
            [$owner, (string) $lockExpiresAtMilliseconds, (string) $nowMilliseconds],
        ) === 1;
    }

    public function write(
        string $key,
        string $owner,
        int $expectedVersion,
        string $payload,
        int $nowMilliseconds,
        int $expiresAtMilliseconds,
    ): bool {
        return $this->client->evaluate(
            self::WRITE,
            [$this->key($key)],
            [
                $owner,
                (string) $expectedVersion,
                $payload,
                (string) $expiresAtMilliseconds,
                (string) $nowMilliseconds,
                (string) self::ttl($expiresAtMilliseconds, $nowMilliseconds),
            ],
        ) === 1;
    }

    public function release(string $key, string $owner): bool
    {
        return $this->client->evaluate(self::RELEASE, [$this->key($key)], [$owner]) === 1;
    }

    public function delete(string $key): bool
    {
        $deleted = $this->client->evaluate(self::DELETE, [$this->key($key)], []);

        return is_int($deleted) && $deleted > 0;
    }

    public function collectGarbage(int $nowMilliseconds, int $limit): int
    {
        return 0;
    }

    private function key(string $key): string
    {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $key) !== 1) {
            throw new SessionStorageException('The session storage key is invalid.');
        }

        return $this->prefix . $key;
    }

    private static function ttl(int $expiresAt, int $now): int
    {
        $ttl = $expiresAt - $now;
        if ($ttl < 1) {
            throw new SessionStorageException('The session record lifetime is invalid.');
        }

        return $ttl;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]{1,19}\z/D', $value) === 1) {
            return (int) $value;
        }

        throw new SessionStorageException('The Redis session record contains an invalid version.');
    }
}
