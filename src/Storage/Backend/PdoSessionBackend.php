<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Backend;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Session\Contract\SessionBackendInterface;
use GouveaTech\Session\Exception\SessionConfigurationException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Storage\Backend\Sql\DataLayerSqlExecutor;
use GouveaTech\Session\Storage\Backend\Sql\PdoSqlExecutor;
use GouveaTech\Session\Storage\Backend\Sql\SqlExecutorInterface;
use GouveaTech\Session\Storage\Distributed\LockAttempt;
use PDO;

/**
 * Session records in MySQL, PostgreSQL or SQLite. Every operation is one fixed, parameterized statement
 * (plus a read-only follow-up query), so it is atomic without opening a transaction. The table must exist:
 * create it with PdoSessionSchema from a migration.
 *
 * Use a dedicated connection. Operations refuse to run while the connection has an open transaction,
 * because session locks taken inside a consumer's business transaction would be rolled back with it or
 * held until it commits.
 */
final class PdoSessionBackend implements SessionBackendInterface
{
    public const MAX_GARBAGE_BATCH = 100_000;
    private const MAX_LOCK_ATTEMPTS = 3;

    private readonly SqlExecutorInterface $sql;
    private readonly string $driver;

    public function __construct(PDO|SqlExecutorInterface $connection, private readonly string $table = PdoSessionSchema::DEFAULT_TABLE)
    {
        PdoSessionSchema::assertTableName($table);
        $this->sql = $connection instanceof PDO ? new PdoSqlExecutor($connection) : $connection;
        $driver = $this->sql->driver();
        if (!in_array($driver, ['mysql', 'pgsql', 'sqlite'], true)) {
            throw new SessionConfigurationException('The PDO session backend supports only MySQL, PostgreSQL and SQLite.');
        }
        $this->driver = $driver;
    }

    public static function fromDataLayer(Connection $connection, string $table = PdoSessionSchema::DEFAULT_TABLE): self
    {
        return new self(new DataLayerSqlExecutor($connection), $table);
    }

    public function lock(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): LockAttempt
    {
        $this->assertUsable();
        // The conditional UPDATE and the classifying SELECT are two statements: when the record was locked at
        // the UPDATE but released before the SELECT, it is live and free, so the lock is simply tried again.
        // Reporting it as missing would silently replace a live session with a new one.
        for ($attempt = 0; $attempt < self::MAX_LOCK_ATTEMPTS; $attempt++) {
            $locked = $this->sql->execute(
                'UPDATE ' . $this->table . ' SET lock_owner = ?, lock_expires_at = ? '
                . 'WHERE session_key = ? AND version > 0 AND expires_at > ? '
                . 'AND (lock_owner IS NULL OR lock_expires_at <= ?)',
                [$owner, $lockExpiresAtMilliseconds, $key, $nowMilliseconds, $nowMilliseconds],
            );
            if ($locked > 0) {
                $row = $this->sql->fetchOne(
                    'SELECT payload, version FROM ' . $this->table . ' WHERE session_key = ? AND lock_owner = ?',
                    [$key, $owner],
                );
                if ($row === null) {
                    // Another request may have taken over after this UPDATE succeeded but before the payload
                    // read. Distinguish a deleted/expired record from a live record whose lock was lost.
                    $current = $this->sql->fetchOne(
                        'SELECT version, expires_at FROM ' . $this->table . ' WHERE session_key = ?',
                        [$key],
                    );
                    if ($current === null
                        || self::integer($current['version'] ?? null) < 1
                        || self::integer($current['expires_at'] ?? null) <= $nowMilliseconds
                    ) {
                        return LockAttempt::missing();
                    }

                    return LockAttempt::busy();
                }

                return LockAttempt::locked(self::decodePayload($row['payload'] ?? null), self::integer($row['version'] ?? null));
            }

            $row = $this->sql->fetchOne(
                'SELECT version, expires_at, lock_owner, lock_expires_at FROM ' . $this->table . ' WHERE session_key = ?',
                [$key],
            );
            if ($row === null) {
                return LockAttempt::missing();
            }
            if (is_string($row['lock_owner'] ?? null) && self::integer($row['lock_expires_at'] ?? null) > $nowMilliseconds) {
                return LockAttempt::busy();
            }
            if (self::integer($row['version'] ?? null) < 1 || self::integer($row['expires_at'] ?? null) <= $nowMilliseconds) {
                return LockAttempt::missing();
            }
        }

        return LockAttempt::busy();
    }

    public function create(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): void
    {
        $this->assertUsable();
        $created = $this->sql->execute(
            'INSERT INTO ' . $this->table . ' (session_key, payload, version, expires_at, lock_owner, lock_expires_at) '
            . 'VALUES (?, NULL, 0, ?, ?, ?)',
            [$key, $lockExpiresAtMilliseconds, $owner, $lockExpiresAtMilliseconds],
        );
        if ($created !== 1) {
            throw new SessionStorageException('The session record could not be created.');
        }
    }

    public function renew(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): bool
    {
        $this->assertUsable();
        $renewed = $this->sql->execute(
            'UPDATE ' . $this->table . ' SET lock_expires_at = ? '
            . 'WHERE session_key = ? AND lock_owner = ? AND lock_expires_at > ?',
            [$lockExpiresAtMilliseconds, $key, $owner, $nowMilliseconds],
        );
        if ($renewed > 0) {
            return true;
        }

        // MySQL counts changed rows, not matched rows: an unchanged expiry still means the lock is owned.
        return $this->sql->fetchOne(
            'SELECT session_key FROM ' . $this->table . ' '
            . 'WHERE session_key = ? AND lock_owner = ? AND lock_expires_at > ?',
            [$key, $owner, $nowMilliseconds],
        ) !== null;
    }

    public function write(
        string $key,
        string $owner,
        int $expectedVersion,
        string $payload,
        int $nowMilliseconds,
        int $expiresAtMilliseconds,
    ): bool {
        $this->assertUsable();

        return $this->sql->execute(
            'UPDATE ' . $this->table . ' SET payload = ?, version = version + 1, expires_at = ?, '
            . 'lock_owner = NULL, lock_expires_at = NULL '
            . 'WHERE session_key = ? AND lock_owner = ? AND version = ? AND lock_expires_at > ?',
            [base64_encode($payload), $expiresAtMilliseconds, $key, $owner, $expectedVersion, $nowMilliseconds],
        ) === 1;
    }

    public function release(string $key, string $owner): bool
    {
        $this->assertUsable();
        $removed = $this->sql->execute(
            'DELETE FROM ' . $this->table . ' WHERE session_key = ? AND lock_owner = ? AND version = 0',
            [$key, $owner],
        );
        $released = $this->sql->execute(
            'UPDATE ' . $this->table . ' SET lock_owner = NULL, lock_expires_at = NULL WHERE session_key = ? AND lock_owner = ?',
            [$key, $owner],
        );

        return $removed + $released > 0;
    }

    public function delete(string $key): bool
    {
        $this->assertUsable();

        return $this->sql->execute('DELETE FROM ' . $this->table . ' WHERE session_key = ?', [$key]) > 0;
    }

    public function collectGarbage(int $nowMilliseconds, int $limit): int
    {
        $this->assertUsable();
        if ($limit < 1 || $limit > self::MAX_GARBAGE_BATCH) {
            throw new SessionConfigurationException('The garbage collection batch must be between 1 and 100000.');
        }
        $condition = 'expires_at <= ? AND (lock_owner IS NULL OR lock_expires_at <= ?)';
        $sql = $this->driver === 'mysql'
            ? 'DELETE FROM ' . $this->table . ' WHERE ' . $condition . ' ORDER BY expires_at LIMIT ' . $limit
            : 'DELETE FROM ' . $this->table . ' WHERE session_key IN (SELECT session_key FROM ' . $this->table
                . ' WHERE ' . $condition . ' ORDER BY expires_at LIMIT ' . $limit . ')';

        return $this->sql->execute($sql, [$nowMilliseconds, $nowMilliseconds]);
    }

    private function assertUsable(): void
    {
        if ($this->sql->inTransaction()) {
            throw new SessionStorageException(
                'The session backend needs a dedicated connection: a transaction is open on this connection.',
            );
        }
    }

    private static function decodePayload(mixed $stored): string
    {
        if (!is_string($stored)) {
            return '';
        }
        $decoded = base64_decode($stored, true);

        return $decoded === false ? '' : $decoded;
    }

    private static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?[0-9]{1,19}\z/D', $value) === 1) {
            return (int) $value;
        }

        throw new SessionStorageException('The session record contains an invalid number.');
    }
}
