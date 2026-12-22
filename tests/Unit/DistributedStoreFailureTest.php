<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Unit;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Exception\SessionAttributeException;
use GouveaTech\Session\Exception\SessionConfigurationException;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\SessionManager;
use GouveaTech\Session\Storage\Distributed\DistributedSessionOptions;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use GouveaTech\Session\Storage\Distributed\SessionGarbageCollector;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;
use GouveaTech\Session\Storage\SessionStoreLifecycleGuard;
use GouveaTech\Session\Tests\Support\ManualClock;
use GouveaTech\Session\Tests\Support\ScriptedBackend;
use PHPUnit\Framework\TestCase;

final class DistributedStoreFailureTest extends TestCase
{
    private ScriptedBackend $backend;
    private ManualClock $clock;
    private SessionConfiguration $configuration;

    protected function setUp(): void
    {
        $this->backend = new ScriptedBackend();
        $this->clock = new ManualClock();
        $this->configuration = new SessionConfiguration();
    }

    public function testWriteFailureDiscardsChangesReleasesTheLockAndKeepsTheStoredSession(): void
    {
        $id = $this->seed(['value' => 'stored']);
        $store = $this->store();
        $store->start($this->configuration, $id);
        $store->set('value', 'pending');
        $this->backend->failNext('write');

        try {
            $store->close();
            self::fail('A failed write must be reported.');
        } catch (SessionStorageException $failure) {
            self::assertStringNotContainsString('secret-dsn-detail', $failure->getMessage());
        }
        self::assertFalse($store->isActive());
        self::assertSame(0, $this->backend->lockedCount(), 'the lock was released after the failed write');
        self::assertSame('stored', $this->read($id));
    }

    public function testFailedAbortStaysPendingAndARetryReleasesWithoutCommitting(): void
    {
        $id = $this->seed(['value' => 'stored']);
        $store = $this->store();
        $store->start($this->configuration, $id);
        $store->set('value', 'never');
        $this->backend->failNext('release');

        try {
            $store->abort();
            self::fail('The failed release must be reported.');
        } catch (SessionStorageException) {
        }
        self::assertFalse($store->isActive());
        self::assertSame(1, $this->backend->lockedCount());
        try {
            $store->start($this->configuration, $id);
            self::fail('A store with a pending discard cannot open another session.');
        } catch (SessionStateException) {
        }

        $store->close();
        self::assertSame(0, $this->backend->lockedCount());
        self::assertNotContains('write', array_slice($this->backend->calls, -2), 'close after a failed abort never writes');
        self::assertSame('stored', $this->read($id));
    }

    public function testRegenerationFailureLeavesTheOldSessionUsableAndRemovesTheUnwrittenRecord(): void
    {
        $id = $this->seed(['value' => 'stored']);
        $store = $this->store();
        $store->start($this->configuration, $id);
        $this->backend->failNext('delete');

        try {
            $store->regenerate();
            self::fail('A rotation that cannot delete the old record must fail.');
        } catch (SessionStorageException) {
        }
        self::assertSame($id, $store->id());
        self::assertCount(1, $this->backend->records, 'the new, unwritten record was removed');
        $store->close();
        self::assertSame('stored', $this->read($id));
    }

    public function testDestroyFailureIsReportedAndTheLockIsReleased(): void
    {
        $id = $this->seed(['value' => 'stored']);
        $store = $this->store();
        $store->start($this->configuration, $id);
        $this->backend->failNext('delete');

        $this->expectException(SessionStorageException::class);
        try {
            $store->destroy();
        } finally {
            self::assertFalse($store->isActive());
            self::assertSame(0, $this->backend->lockedCount());
        }
    }

    public function testStartFailureReleasesAnyLockTakenAndOpensNothing(): void
    {
        $this->backend->failNext('create');
        $store = $this->store();
        try {
            $store->start($this->configuration);
            self::fail('A failed creation must not open a session.');
        } catch (SessionStorageException) {
        }
        self::assertFalse($store->isActive());
        self::assertSame([], $this->backend->records);
    }

    public function testLeaseRenewalFailureStopsTheRequestBeforeItCanWrite(): void
    {
        $id = $this->seed(['value' => 'stored']);
        $store = $this->store();
        $store->start($this->configuration, $id);
        $this->clock->advance(800);
        $this->backend->failNext('renew');

        $this->expectException(SessionStorageException::class);
        $store->set('value', 'x');
    }

    public function testNamespaceResolverMustReturnANamespaceAndIsCalledPerStart(): void
    {
        $calls = 0;
        $store = new DistributedSessionStore($this->backend, function () use (&$calls): SessionNamespace {
            $calls++;

            return new SessionNamespace('app', 'tenant-' . $calls);
        }, $this->options(), null, $this->clock);
        $store->start($this->configuration);
        $store->close();
        $store->start($this->configuration);
        $store->close();
        self::assertSame(2, $calls);

        $bad = new DistributedSessionStore($this->backend, static fn (): string => 'not-a-namespace', $this->options(), null, $this->clock);
        $this->expectException(SessionConfigurationException::class);
        $bad->start($this->configuration);
    }

    public function testRejectsInvalidAttributesAndOperationsOutsideAnOpenSession(): void
    {
        $store = $this->store();
        try {
            $store->get('anything');
            self::fail('No access before start.');
        } catch (SessionStateException) {
        }
        $store->start($this->configuration);
        foreach (['bad name', '1digit', str_repeat('a', 129), ''] as $name) {
            try {
                $store->set($name, 'x');
                self::fail('Invalid attribute names are refused: ' . $name);
            } catch (SessionAttributeException) {
            }
        }
        try {
            $store->set('object', new \stdClass());
            self::fail('Objects are refused.');
        } catch (SessionAttributeException) {
        }
        try {
            $store->start($this->configuration);
            self::fail('A store serves one session at a time.');
        } catch (SessionStateException) {
        }
        $store->close();
        $store->close();
        $store->abort();
        self::assertFalse($store->isActive());
    }

    public function testCoreScopeGuardNeverCommitsADestroyedSession(): void
    {
        $id = $this->seed(['value' => 'stored']);
        $guard = new SessionStoreLifecycleGuard($this->store());
        $manager = new SessionManager($guard, $this->configuration, $this->clock);
        $manager->start($id);
        $manager->invalidate();
        $guard->close();

        self::assertSame([], $this->backend->records);
    }

    public function testGarbageCollectorUsesTheClockAndDelegatesTheBatchLimit(): void
    {
        self::assertSame(0, (new SessionGarbageCollector($this->backend, $this->clock))->collect(10));
        self::assertContains('collectGarbage', $this->backend->calls);
    }

    /** @param array<string, mixed> $attributes */
    private function seed(array $attributes): string
    {
        $store = $this->store();
        $store->start($this->configuration);
        foreach ($attributes as $key => $value) {
            $store->set($key, $value);
        }
        $id = $store->id();
        $store->close();

        return $id;
    }

    private function read(string $id): mixed
    {
        $store = $this->store();
        $store->start($this->configuration, $id);
        $value = $store->id() === $id ? $store->get('value') : null;
        $store->abort();

        return $value;
    }

    private function store(): DistributedSessionStore
    {
        return new DistributedSessionStore($this->backend, new SessionNamespace('app'), $this->options(), null, $this->clock);
    }

    private function options(): DistributedSessionOptions
    {
        return new DistributedSessionOptions(lockTtlMilliseconds: 1_000, lockWaitMilliseconds: 0);
    }
}
