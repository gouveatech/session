<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Distributed;

use GouveaTech\Session\Contract\SessionBackendInterface;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Storage\Backend\PdoSessionBackend;
use GouveaTech\Session\Storage\Distributed\DistributedSessionOptions;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;
use GouveaTech\Session\Tests\Support\BackendFactory;

abstract class PdoBackendTestCase extends DistributedBackendTestCase
{
    protected function prepareStorage(): void
    {
        BackendFactory::createSchema($this->spec());
    }

    protected function cleanupStorage(): void
    {
        BackendFactory::dropSchema($this->spec());
    }

    protected function unavailableBackend(): SessionBackendInterface
    {
        return new PdoSessionBackend(BackendFactory::pdo($this->spec()), 'gt_missing_session_table');
    }

    public function testRefusesToRunInsideAConsumerTransactionAndWritesNothing(): void
    {
        $pdo = BackendFactory::pdo($this->spec());
        $store = new DistributedSessionStore(
            new PdoSessionBackend($pdo, $this->spec()['table'] ?? 'gt_sessions'),
            new SessionNamespace('app'),
            new DistributedSessionOptions(lockWaitMilliseconds: 0),
            null,
            $this->clock,
        );
        $pdo->beginTransaction();
        try {
            $store->start($this->configuration);
            self::fail('The backend must refuse a connection with an open business transaction.');
        } catch (SessionStorageException) {
            self::assertTrue($pdo->inTransaction(), 'the consumer transaction is left untouched');
        } finally {
            $pdo->rollBack();
        }

        $count = $pdo->query('SELECT COUNT(*) FROM ' . ($this->spec()['table'] ?? 'gt_sessions'));
        self::assertNotFalse($count);
        self::assertSame(0, (int) $count->fetchColumn());
    }
}
