<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Support;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Session\Contract\SessionBackendInterface;
use GouveaTech\Session\Storage\Backend\PdoSessionBackend;
use GouveaTech\Session\Storage\Backend\PdoSessionSchema;
use GouveaTech\Session\Storage\Backend\RedisSessionBackend;
use PDO;
use RuntimeException;

/**
 * Builds real backends for the test suite from a JSON-friendly specification, so the parent test and its
 * worker processes open the same storage. Only local, disposable servers are accepted.
 *
 * @phpstan-type BackendSpec array{type: string, path?: string, dsn?: string, user?: string, password?: string, table?: string, host?: string, port?: int, prefix?: string}
 */
final class BackendFactory
{
    /** @param BackendSpec $spec */
    public static function create(array $spec): SessionBackendInterface
    {
        return match ($spec['type']) {
            'sqlite' => new PdoSessionBackend(self::sqlite($spec['path'] ?? ''), $spec['table'] ?? 'gt_sessions'),
            'datalayer-sqlite' => PdoSessionBackend::fromDataLayer(
                Connection::connect(ConnectionConfig::sqlite($spec['path'] ?? '')),
                $spec['table'] ?? 'gt_sessions',
            ),
            'mysql', 'pgsql' => new PdoSessionBackend(self::server($spec), $spec['table'] ?? 'gt_sessions'),
            'redis' => new RedisSessionBackend(self::redis($spec), $spec['prefix'] ?? 'gt-test:'),
            default => throw new RuntimeException('Unknown backend type.'),
        };
    }

    /** @param BackendSpec $spec */
    public static function pdo(array $spec): PDO
    {
        return match ($spec['type']) {
            'sqlite', 'datalayer-sqlite' => self::sqlite($spec['path'] ?? ''),
            'mysql', 'pgsql' => self::server($spec),
            default => throw new RuntimeException('The backend is not a PDO backend.'),
        };
    }

    /** @param BackendSpec $spec */
    public static function createSchema(array $spec): void
    {
        $pdo = self::pdo($spec);
        $driver = $spec['type'] === 'datalayer-sqlite' ? 'sqlite' : $spec['type'];
        foreach (PdoSessionSchema::statements($driver, $spec['table'] ?? 'gt_sessions') as $statement) {
            $pdo->exec($statement);
        }
    }

    /** @param BackendSpec $spec */
    public static function dropSchema(array $spec): void
    {
        self::pdo($spec)->exec('DROP TABLE IF EXISTS ' . ($spec['table'] ?? 'gt_sessions'));
    }

    public static function assertLocalHost(string $host): void
    {
        if (!in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('Session backend tests run only against local, disposable servers.');
        }
    }

    private static function sqlite(string $path): PDO
    {
        if ($path === '') {
            throw new RuntimeException('The SQLite test database path is missing.');
        }

        return new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 30]);
    }

    /** @param BackendSpec $spec */
    private static function server(array $spec): PDO
    {
        $dsn = $spec['dsn'] ?? '';
        if (preg_match('/host=([^;]+)/', $dsn, $match) !== 1) {
            throw new RuntimeException('The test DSN must name a host.');
        }
        self::assertLocalHost($match[1]);

        return new PDO($dsn, $spec['user'] ?? null, $spec['password'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    /** @param BackendSpec $spec */
    private static function redis(array $spec): object
    {
        $host = $spec['host'] ?? '';
        self::assertLocalHost($host);
        if (!class_exists(\Redis::class)) {
            throw new RuntimeException('ext-redis is required for the Redis session backend tests.');
        }
        $redis = new \Redis();
        $redis->connect($host, $spec['port'] ?? 6379, 2.0);

        return $redis;
    }
}
