<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Distributed;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Storage\Backend\PdoSessionBackend;
use GouveaTech\Session\Storage\Distributed\DistributedSessionOptions;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;

/** The PDO backend running on a gouveatech/datalayer connection instead of a raw PDO handle. */
final class DataLayerSqliteBackendTest extends PdoBackendTestCase
{
    private string $path = '';

    protected function spec(): array
    {
        return ['type' => 'datalayer-sqlite', 'path' => $this->path, 'table' => 'gt_sessions'];
    }

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::fail('pdo_sqlite is required for the DataLayer session backend test.');
        }
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-session-dl-' . bin2hex(random_bytes(6)) . '.sqlite';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ([$this->path, $this->path . '-journal'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testRefusesADataLayerConnectionInsideABusinessTransaction(): void
    {
        $connection = Connection::connect(ConnectionConfig::sqlite($this->path));
        $store = new DistributedSessionStore(
            PdoSessionBackend::fromDataLayer($connection),
            new SessionNamespace('app'),
            new DistributedSessionOptions(lockWaitMilliseconds: 0),
            null,
            $this->clock,
        );
        $connection->beginTransaction();
        try {
            $store->start($this->configuration);
            self::fail('The DataLayer transaction must be left alone.');
        } catch (SessionStorageException) {
            self::assertTrue($connection->inTransaction());
        } finally {
            $connection->rollBack();
        }
    }
}
