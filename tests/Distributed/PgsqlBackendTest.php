<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Distributed;

/** Runs against a disposable Pgsql server (CI service container) named by GT_SESSION_PGSQL_DSN. */
final class PgsqlBackendTest extends PdoBackendTestCase
{
    private string $table = '';

    protected function spec(): array
    {
        return [
            'type' => 'pgsql',
            'dsn' => (string) ServerEnvironment::value('GT_SESSION_PGSQL_DSN'),
            'user' => (string) ServerEnvironment::value('GT_SESSION_PGSQL_USER'),
            'password' => (string) ServerEnvironment::value('GT_SESSION_PGSQL_PASSWORD'),
            'table' => $this->table,
        ];
    }

    protected function setUp(): void
    {
        ServerEnvironment::requireOrSkip($this, 'PGSQL', 'GT_SESSION_PGSQL_DSN', 'pdo_pgsql');
        $this->table = 'gt_sess_' . bin2hex(random_bytes(4));
        parent::setUp();
    }
}
