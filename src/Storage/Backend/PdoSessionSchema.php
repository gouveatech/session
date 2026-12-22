<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Backend;

use GouveaTech\Session\Exception\SessionConfigurationException;

/**
 * DDL for the session table, to run from a migration or a deployment step. The session backend never runs
 * DDL itself, so no HTTP request creates or alters tables.
 */
final class PdoSessionSchema
{
    public const DEFAULT_TABLE = 'gt_sessions';
    private const TABLE_PATTERN = '/\A[a-z][a-z0-9_]{0,47}\z/D';

    private function __construct()
    {
    }

    public static function assertTableName(string $table): void
    {
        if (preg_match(self::TABLE_PATTERN, $table) !== 1) {
            throw new SessionConfigurationException('The session table name must be 1 to 48 lowercase letters, digits or underscores.');
        }
    }

    /**
     * @param 'mysql'|'pgsql'|'sqlite'|string $driver
     * @return list<string>
     */
    public static function statements(string $driver, string $table = self::DEFAULT_TABLE): array
    {
        self::assertTableName($table);
        $index = $table . '_expires_at';

        return match ($driver) {
            'mysql' => [
                'CREATE TABLE ' . $table . ' ('
                . 'session_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
                . 'payload LONGTEXT CHARACTER SET ascii COLLATE ascii_bin NULL, '
                . 'version BIGINT NOT NULL, '
                . 'expires_at BIGINT NOT NULL, '
                . 'lock_owner CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL, '
                . 'lock_expires_at BIGINT NULL, '
                . 'PRIMARY KEY (session_key), '
                . 'KEY ' . $index . ' (expires_at)'
                . ') ENGINE=InnoDB',
            ],
            'pgsql' => [
                'CREATE TABLE ' . $table . ' ('
                . 'session_key VARCHAR(64) NOT NULL PRIMARY KEY, '
                . 'payload TEXT NULL, '
                . 'version BIGINT NOT NULL, '
                . 'expires_at BIGINT NOT NULL, '
                . 'lock_owner VARCHAR(32) NULL, '
                . 'lock_expires_at BIGINT NULL)',
                'CREATE INDEX ' . $index . ' ON ' . $table . ' (expires_at)',
            ],
            'sqlite' => [
                'CREATE TABLE ' . $table . ' ('
                . 'session_key TEXT NOT NULL PRIMARY KEY, '
                . 'payload TEXT NULL, '
                . 'version INTEGER NOT NULL, '
                . 'expires_at INTEGER NOT NULL, '
                . 'lock_owner TEXT NULL, '
                . 'lock_expires_at INTEGER NULL)',
                'CREATE INDEX ' . $index . ' ON ' . $table . ' (expires_at)',
            ],
            default => throw new SessionConfigurationException('The session table supports only MySQL, PostgreSQL and SQLite.'),
        };
    }
}
