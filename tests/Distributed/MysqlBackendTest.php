<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Distributed;

/** Runs against a disposable Mysql server (CI service container) named by GT_SESSION_MYSQL_DSN. */
final class MysqlBackendTest extends PdoBackendTestCase
{
    private string $table = '';

    protected function spec(): array
    {
        return [
            'type' => 'mysql',
            'dsn' => (string) ServerEnvironment::value('GT_SESSION_MYSQL_DSN'),
            'user' => (string) ServerEnvironment::value('GT_SESSION_MYSQL_USER'),
            'password' => (string) ServerEnvironment::value('GT_SESSION_MYSQL_PASSWORD'),
            'table' => $this->table,
        ];
    }

    protected function setUp(): void
    {
        ServerEnvironment::requireOrSkip($this, 'MYSQL', 'GT_SESSION_MYSQL_DSN', 'pdo_mysql');
        $this->table = 'gt_sess_' . bin2hex(random_bytes(4));
        parent::setUp();
    }
}
