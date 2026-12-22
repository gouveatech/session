<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Distributed;

final class SqliteBackendTest extends PdoBackendTestCase
{
    private string $path = '';

    protected function spec(): array
    {
        return ['type' => 'sqlite', 'path' => $this->path, 'table' => 'gt_sessions'];
    }

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::fail('pdo_sqlite is required: SQLite is the local, always-on session backend test.');
        }
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-session-' . bin2hex(random_bytes(6)) . '.sqlite';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ([$this->path, $this->path . '-journal', $this->path . '-wal', $this->path . '-shm'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
