<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Distributed;

use Fiber;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionBackendInterface;
use GouveaTech\Session\Exception\SessionCodecException;
use GouveaTech\Session\Exception\SessionConflictException;
use GouveaTech\Session\Exception\SessionLockTimeoutException;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\SessionManager;
use GouveaTech\Session\Storage\Distributed\DistributedSessionOptions;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use GouveaTech\Session\Storage\Distributed\LockStatus;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;
use GouveaTech\Session\Tests\Support\BackendFactory;
use GouveaTech\Session\Tests\Support\ManualClock;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Runs the same contract, store and concurrency tests against every real backend.
 *
 * @phpstan-import-type BackendSpec from BackendFactory
 */
abstract class DistributedBackendTestCase extends TestCase
{
    private const WORKER = __DIR__ . '/../Fixtures/distributed-worker.php';

    protected ManualClock $clock;
    protected SessionConfiguration $configuration;

    /** @return BackendSpec */
    abstract protected function spec(): array;

    abstract protected function prepareStorage(): void;

    abstract protected function cleanupStorage(): void;

    /** A backend wired to the real server whose next operation fails (missing table, closed connection). */
    abstract protected function unavailableBackend(): SessionBackendInterface;

    protected function supportsGarbageCollection(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        $this->clock = new ManualClock();
        $this->configuration = new SessionConfiguration();
        $this->prepareStorage();
    }

    protected function tearDown(): void
    {
        $this->cleanupStorage();
    }

    protected function backend(): SessionBackendInterface
    {
        return BackendFactory::create($this->spec());
    }

    // ---- Backend contract -------------------------------------------------------------------------------

    public function testUnknownKeyIsMissing(): void
    {
        $attempt = $this->backend()->lock(self::key(), self::owner(), $this->now(), $this->now() + 1000);

        self::assertSame(LockStatus::Missing, $attempt->status);
    }

    public function testNewRecordIsBusyUntilReleasedAndAnUnwrittenRecordDisappears(): void
    {
        $backend = $this->backend();
        $other = $this->backend();
        $key = self::key();
        $owner = self::owner();
        $backend->create($key, $owner, $this->now(), $this->now() + 1000);

        self::assertSame(LockStatus::Busy, $other->lock($key, self::owner(), $this->now(), $this->now() + 1000)->status);
        self::assertTrue($backend->release($key, $owner));
        self::assertSame(LockStatus::Missing, $other->lock($key, self::owner(), $this->now(), $this->now() + 1000)->status);
    }

    public function testCreatingAnExistingKeyFails(): void
    {
        $backend = $this->backend();
        $key = self::key();
        $backend->create($key, self::owner(), $this->now(), $this->now() + 1000);

        $this->expectException(\Throwable::class);
        $this->backend()->create($key, self::owner(), $this->now(), $this->now() + 1000);
    }

    public function testWriteIsFencedByOwnerAndVersion(): void
    {
        $backend = $this->backend();
        $key = self::key();
        $owner = self::owner();
        $now = $this->now();
        $backend->create($key, $owner, $now, $now + 1000);

        self::assertFalse($backend->write($key, self::owner(), 0, 'intruder', $now, $now + 60_000), 'foreign owner');
        self::assertFalse($backend->write($key, $owner, 1, 'wrong-version', $now, $now + 60_000), 'stale version');
        self::assertTrue($backend->write($key, $owner, 0, "payload-\x00-\xFF", $now, $now + 60_000));
        self::assertFalse($backend->write($key, $owner, 0, 'twice', $now, $now + 60_000), 'the write released the lock');

        $attempt = $this->backend()->lock($key, self::owner(), $now, $now + 1000);
        self::assertSame(LockStatus::Locked, $attempt->status);
        self::assertSame("payload-\x00-\xFF", $attempt->payload);
        self::assertSame(1, $attempt->version);
    }

    public function testExpiredLeaseIsTakenOverAndTheFormerOwnerCanNoLongerWriteOrRenew(): void
    {
        [$key, $now] = $this->seedRecord('v1');
        $first = self::owner();
        $second = self::owner();
        $backend = $this->backend();

        self::assertSame(LockStatus::Locked, $backend->lock($key, $first, $now, $now + 1000)->status);
        self::assertSame(LockStatus::Busy, $this->backend()->lock($key, $second, $now + 999, $now + 1999)->status);
        $taken = $this->backend()->lock($key, $second, $now + 1000, $now + 2000);
        self::assertSame(LockStatus::Locked, $taken->status);

        self::assertFalse($backend->renew($key, $first, $now + 1001, $now + 2001));
        self::assertFalse($backend->write($key, $first, $taken->version, 'stale', $now + 1001, $now + 60_000));
        self::assertFalse($backend->release($key, $first), 'the former owner releases nothing');
        self::assertTrue($this->backend()->write($key, $second, $taken->version, 'newer', $now + 1002, $now + 60_000));

        $final = $this->backend()->lock($key, self::owner(), $now + 1003, $now + 2003);
        self::assertSame('newer', $final->payload);
        self::assertSame(2, $final->version);
    }

    public function testExpiredLeaseCannotBeRenewedOrWrittenBeforeTakeover(): void
    {
        [$renewKey, $now] = $this->seedRecord('renewal-seed');
        $renewOwner = self::owner();
        $renewBackend = $this->backend();
        self::assertSame(LockStatus::Locked, $renewBackend->lock($renewKey, $renewOwner, $now, $now + 1000)->status);

        self::assertFalse(
            $renewBackend->renew($renewKey, $renewOwner, $now + 1000, $now + 2000),
            'an owner cannot renew after its lease has expired, even if nobody has taken over yet',
        );

        [$writeKey, $writeNow] = $this->seedRecord('write-seed');
        $writeOwner = self::owner();
        $writeBackend = $this->backend();
        self::assertSame(LockStatus::Locked, $writeBackend->lock($writeKey, $writeOwner, $writeNow, $writeNow + 1000)->status);

        self::assertFalse(
            $writeBackend->write($writeKey, $writeOwner, 1, 'expired-owner-write', $writeNow + 1000, $writeNow + 60_000),
            'an expired owner cannot commit before a new owner acquires the lease',
        );
    }

    public function testRenewExtendsTheLeaseOfTheCurrentOwner(): void
    {
        [$key, $now] = $this->seedRecord('v1');
        $owner = self::owner();
        $backend = $this->backend();
        $backend->lock($key, $owner, $now, $now + 1000);

        self::assertTrue($backend->renew($key, $owner, $now + 900, $now + 1900));
        self::assertTrue($backend->renew($key, $owner, $now + 900, $now + 1900), 'renewing to the same expiry still succeeds');
        self::assertSame(LockStatus::Busy, $this->backend()->lock($key, self::owner(), $now + 1500, $now + 2500)->status);
        self::assertSame(LockStatus::Locked, $this->backend()->lock($key, self::owner(), $now + 1900, $now + 2900)->status);
    }

    public function testDeleteIsAuthoritativeAndALaterWriteCannotResurrectTheRecord(): void
    {
        [$key, $now] = $this->seedRecord('v1');
        $owner = self::owner();
        $holder = $this->backend();
        $attempt = $holder->lock($key, $owner, $now, $now + 1000);

        self::assertTrue($this->backend()->delete($key));
        self::assertFalse($holder->write($key, $owner, $attempt->version, 'resurrected', $now, $now + 60_000));
        self::assertSame(LockStatus::Missing, $this->backend()->lock($key, self::owner(), $now, $now + 1000)->status);
        self::assertFalse($this->backend()->delete($key));
    }

    public function testExpiredRecordIsMissingAndGarbageCollectionSparesLiveAndLockedRecords(): void
    {
        [$expired, $now] = $this->seedRecord('old', 1_000);
        [$live] = $this->seedRecord('live', 600_000);
        [$lockedExpired] = $this->seedRecord('locked', 1_000);
        $owner = self::owner();
        self::assertSame(LockStatus::Locked, $this->backend()->lock($lockedExpired, $owner, $now, $now + 600_000)->status);

        $later = $now + 5_000;
        self::assertSame(LockStatus::Missing, $this->backend()->lock($expired, self::owner(), $later, $later + 1000)->status);

        $removed = $this->backend()->collectGarbage($later, 100);
        if ($this->supportsGarbageCollection()) {
            self::assertSame(1, $removed);
        } else {
            self::assertSame(0, $removed, 'Redis expires records itself');
        }
        self::assertSame(LockStatus::Locked, $this->backend()->lock($live, self::owner(), $later, $later + 1000)->status);
        self::assertSame(LockStatus::Busy, $this->backend()->lock($lockedExpired, self::owner(), $later, $later + 1000)->status);
    }

    // ---- Store behaviour ---------------------------------------------------------------------------------

    public function testRoundTripPreservesEverySupportedType(): void
    {
        $values = [
            'int' => PHP_INT_MAX,
            'negative' => -42,
            'float' => 1.0,
            'fraction' => 0.1,
            'true' => true,
            'false' => false,
            'null' => null,
            'binary' => "\x00\xFF\xFEnul",
            'unicode' => 'Olá, açaí 漢字',
            'nested' => ['list' => [1, 2, 3], 'map' => ['a' => ['b' => 'c']], 7 => 'int-key'],
            'empty' => [],
        ];
        $store = $this->store();
        $store->start($this->configuration);
        foreach ($values as $key => $value) {
            $store->set($key, $value);
        }
        $id = $store->id();
        $store->close();

        $reader = $this->store();
        $reader->start($this->configuration, $id);
        self::assertSame($id, $reader->id());
        foreach ($values as $key => $value) {
            self::assertSame($value, $reader->get($key), $key);
        }
        $reader->close();
    }

    public function testUnknownExpiredOrMalformedIdentifiersNeverBecomeSessions(): void
    {
        $id = $this->seedSession(['user' => 'ana']);
        $candidates = [
            'short' => 'abc',
            'unknown' => str_repeat('a', 64),
            'uppercase' => strtoupper($id),
            'padded' => $id . '0',
            'symbols' => str_repeat('-', 64),
        ];
        foreach ($candidates as $label => $candidate) {
            $store = $this->store();
            $store->start($this->configuration, $candidate);
            self::assertNotSame($candidate, $store->id(), $label);
            self::assertNotSame($id, $store->id(), $label);
            self::assertFalse($store->has('user'), $label);
            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $store->id());
            $store->abort();
        }

        $this->clock->advance(($this->configuration->idleTimeoutSeconds + 61) * 1000);
        $store = $this->store();
        $store->start($this->configuration, $id);
        self::assertNotSame($id, $store->id(), 'an expired record is not reopened');
        $store->abort();
    }

    public function testRegenerationInvalidatesTheOldIdentifierImmediatelyAndAbortNeverRestoresIt(): void
    {
        $id = $this->seedSession(['user' => 'ana']);
        $store = $this->store();
        $store->start($this->configuration, $id);
        $store->regenerate();
        $newId = $store->id();
        self::assertNotSame($id, $newId);
        self::assertSame('ana', $store->get('user'), 'attributes follow the new identifier');

        $old = $this->store();
        $old->start($this->configuration, $id);
        self::assertNotSame($id, $old->id(), 'the old identifier is gone before the request ends');
        $old->abort();

        $store->abort();
        foreach ([$id, $newId] as $gone) {
            $probe = $this->store();
            $probe->start($this->configuration, $gone);
            self::assertNotSame($gone, $probe->id(), 'abort restores neither identifier');
            $probe->abort();
        }
    }

    public function testRegeneratedSessionIsReadableUnderTheNewIdentifierAfterClose(): void
    {
        $id = $this->seedSession(['user' => 'ana']);
        $store = $this->store();
        $store->start($this->configuration, $id);
        $store->regenerate();
        $newId = $store->id();
        $store->set('role', 'admin');
        $store->close();

        $reader = $this->store();
        $reader->start($this->configuration, $newId);
        self::assertSame($newId, $reader->id());
        self::assertSame(['ana', 'admin'], [$reader->get('user'), $reader->get('role')]);
        $reader->close();
    }

    public function testDestroyRemovesTheSessionAndANewerHolderCannotWriteItBack(): void
    {
        $id = $this->seedSession(['user' => 'ana']);
        $stale = $this->store();
        $stale->start($this->configuration, $id);
        $stale->set('user', 'stale');

        $this->clock->advance(1_001);
        $logout = $this->store();
        $logout->start($this->configuration, $id);
        $logout->destroy();
        self::assertFalse($logout->isActive());

        try {
            $stale->close();
            self::fail('A request that lost the session must not write it back.');
        } catch (SessionConflictException) {
        }

        $probe = $this->store();
        $probe->start($this->configuration, $id);
        self::assertNotSame($id, $probe->id());
        self::assertFalse($probe->has('user'));
        $probe->abort();
    }

    public function testStaleWriterCannotOverwriteANewerSession(): void
    {
        $id = $this->seedSession(['value' => 'seed']);
        $slow = $this->store();
        $slow->start($this->configuration, $id);
        $slow->set('value', 'slow');

        $this->clock->advance(1_500);
        $fast = $this->store();
        $fast->start($this->configuration, $id);
        self::assertSame('seed', $fast->get('value'));
        $fast->set('value', 'fast');
        $fast->close();

        $this->expectExceptionObject(new SessionConflictException(
            'The session was changed, rotated or destroyed by another request; pending changes were discarded.',
        ));
        try {
            $slow->close();
        } finally {
            self::assertSame('fast', $this->read($id, 'value'));
            self::assertFalse($slow->isActive());
        }
    }

    public function testExpiredLeaseCannotCommitBeforeAnotherRequestTakesItOver(): void
    {
        $id = $this->seedSession(['value' => 'seed']);
        $slow = $this->store();
        $slow->start($this->configuration, $id);
        $slow->set('value', 'late-write');
        $this->clock->advance(1_001);

        try {
            $slow->close();
            self::fail('An expired lease must fail closed even if no other request has taken it over.');
        } catch (SessionConflictException) {
        }

        self::assertSame('seed', $this->read($id, 'value'));
        self::assertFalse($slow->isActive());
    }

    public function testLeaseRenewalProtectsALongRequestAndDetectsATakeover(): void
    {
        $id = $this->seedSession(['value' => 'seed']);
        $long = $this->store();
        $long->start($this->configuration, $id);
        $this->clock->advance(600);
        $long->set('value', 'long');
        $this->clock->advance(600);

        $other = $this->store();
        try {
            $other->start($this->configuration, $id);
            self::fail('The renewed lease must still hold the session.');
        } catch (SessionLockTimeoutException) {
        }
        $long->close();
        self::assertSame('long', $this->read($id, 'value'));

        $victim = $this->store();
        $victim->start($this->configuration, $id);
        $this->clock->advance(1_000);
        $thief = $this->store();
        $thief->start($this->configuration, $id);
        $this->clock->advance(10);
        try {
            $victim->get('value');
            self::fail('A takeover must be detected on the next access after half the lease.');
        } catch (SessionConflictException) {
        }
        $thief->close();
        $victim->close();
    }

    public function testWaitingForABusySessionTimesOutWithoutTouchingIt(): void
    {
        $id = $this->seedSession(['value' => 'seed']);
        $holder = $this->store();
        $holder->start($this->configuration, $id);

        $waits = 0;
        $waiter = $this->store(options: new DistributedSessionOptions(lockTtlMilliseconds: 60_000, lockWaitMilliseconds: 250, retryIntervalMilliseconds: 50), sleeper: function (int $milliseconds) use (&$waits): void {
            $waits++;
            $this->clock->advance($milliseconds);
        });
        try {
            $waiter->start($this->configuration, $id);
            self::fail('The waiter must give up after the configured wait.');
        } catch (SessionLockTimeoutException) {
        }
        self::assertGreaterThanOrEqual(5, $waits);
        self::assertFalse($waiter->isActive());

        $holder->set('value', 'holder');
        $holder->close();
        self::assertSame('holder', $this->read($id, 'value'));
    }

    public function testWaitingRequestProceedsOnceTheHolderReleasesAndSeesItsWrite(): void
    {
        $id = $this->seedSession(['count' => 1]);
        $holder = $this->store();
        $holder->start($this->configuration, $id);
        $holder->set('count', 2);

        $waiter = $this->store(
            options: new DistributedSessionOptions(lockTtlMilliseconds: 60_000, lockWaitMilliseconds: 5_000),
            sleeper: function (int $milliseconds) use ($holder): void {
                if ($holder->isActive()) {
                    $holder->close();
                }
                $this->clock->advance($milliseconds);
            },
        );
        $waiter->start($this->configuration, $id);
        self::assertSame(2, $waiter->get('count'));
        $waiter->close();
    }

    public function testNamespacesIsolateApplicationsAndTenants(): void
    {
        $origin = new SessionNamespace('billing', 'tenant-a');
        $store = $this->store(namespace: $origin);
        $store->start($this->configuration);
        $store->set('secret', 'tenant-a-only');
        $id = $store->id();
        $store->close();

        foreach ([new SessionNamespace('billing', 'tenant-b'), new SessionNamespace('billing'), new SessionNamespace('crm', 'tenant-a')] as $foreign) {
            $probe = $this->store(namespace: $foreign);
            $probe->start($this->configuration, $id);
            self::assertNotSame($id, $probe->id());
            self::assertFalse($probe->has('secret'));
            $probe->abort();
        }

        $owner = $this->store(namespace: $origin);
        $owner->start($this->configuration, $id);
        self::assertSame('tenant-a-only', $owner->get('secret'));
        $owner->close();
    }

    public function testCorruptPayloadIsDiscardedAndNeverExposed(): void
    {
        $namespace = new SessionNamespace('app');
        $id = str_repeat('c', 64);
        $key = $namespace->storageKey($id);
        $backend = $this->backend();
        $owner = self::owner();
        $now = $this->now();
        $backend->create($key, $owner, $now, $now + 1000);
        $backend->write($key, $owner, 0, 'gts1:O:8:"stdClass":1:{s:6:"secret";s:4:"leak";}', $now, $now + 600_000);

        $store = $this->store();
        $store->start($this->configuration, $id);
        self::assertNotSame($id, $store->id());
        self::assertFalse($store->has('secret'));
        $store->abort();
        self::assertSame(LockStatus::Missing, $this->backend()->lock($key, self::owner(), $now, $now + 1000)->status, 'the corrupt record is removed');
    }

    public function testOversizedPayloadIsRefusedAndTheStoredSessionIsKept(): void
    {
        $id = $this->seedSession(['value' => 'kept']);
        $store = $this->store(options: new DistributedSessionOptions(lockTtlMilliseconds: 1_000, lockWaitMilliseconds: 0, maxPayloadBytes: 1_024));
        $store->start($this->configuration, $id);
        $store->set('blob', str_repeat('x', 2_048));
        try {
            $store->close();
            self::fail('An oversized payload must not be written.');
        } catch (SessionCodecException) {
        }

        self::assertSame('kept', $this->read($id, 'value'));
        self::assertNull($this->read($id, 'blob'));
    }

    public function testSessionManagerRunsTheFullLifecycleOnTheDistributedStore(): void
    {
        $manager = new SessionManager($this->store(), $this->configuration, $this->clock);
        $manager->start();
        $anonymousId = $manager->id();
        $manager->set('cart', ['sku-1']);
        $manager->close();

        $login = new SessionManager($this->store(), $this->configuration, $this->clock);
        $login->start($anonymousId);
        $login->regenerate();
        $login->set('user', 42);
        $authenticatedId = $login->id();
        $login->close();
        self::assertNotSame($anonymousId, $authenticatedId);

        $next = new SessionManager($this->store(), $this->configuration, $this->clock);
        $next->start($authenticatedId);
        self::assertSame([42, ['sku-1']], [$next->get('user'), $next->get('cart')]);
        $next->invalidate();
        self::assertTrue($next->isInvalidated());

        $idle = new SessionManager($this->store(), $this->configuration, $this->clock);
        $idle->start($authenticatedId);
        self::assertNotSame($authenticatedId, $idle->id());
        self::assertNull($idle->get('user'));
        $idle->abort();
    }

    public function testInfrastructureFailureIsReportedWithoutFallbackAndTheNextRequestRecovers(): void
    {
        $broken = new DistributedSessionStore($this->unavailableBackend(), new SessionNamespace('app'), new DistributedSessionOptions(lockWaitMilliseconds: 0), null, $this->clock);
        try {
            $broken->start($this->configuration);
            self::fail('A failing backend must not open a session.');
        } catch (SessionStorageException) {
        }
        self::assertFalse($broken->isActive());
        try {
            $broken->id();
            self::fail('No identifier may be issued after a failed start.');
        } catch (SessionStateException) {
        }

        $id = $this->seedSession(['value' => 'healthy']);
        self::assertSame('healthy', $this->read($id, 'value'));
    }

    public function testFibersUseIndependentStoresAndASecondFiberCannotEnterABusySession(): void
    {
        $first = $this->store();
        $second = $this->store();
        $fiberA = new Fiber(function () use ($first): string {
            $first->start($this->configuration);
            $first->set('owner', 'fiber-a');
            Fiber::suspend($first->id());
            $first->close();

            return 'a-closed';
        });
        $fiberB = new Fiber(function () use ($second): string {
            $second->start($this->configuration);
            $second->set('owner', 'fiber-b');
            Fiber::suspend($second->id());
            $second->close();

            return 'b-closed';
        });
        $idA = $fiberA->start();
        $idB = $fiberB->start();
        self::assertIsString($idA);
        self::assertIsString($idB);
        self::assertNotSame($idA, $idB);

        $contender = new Fiber(function () use ($idA): string {
            $store = $this->store();
            try {
                $store->start($this->configuration, $idA);

                return 'entered';
            } catch (SessionLockTimeoutException) {
                return 'timed-out';
            }
        });
        self::assertSame('timed-out', $contender->start() ?? $contender->getReturn());

        $fiberB->resume();
        $fiberA->resume();
        self::assertSame(['a-closed', 'b-closed'], [$fiberA->getReturn(), $fiberB->getReturn()]);
        self::assertSame('fiber-a', $this->read($idA, 'owner'));
        self::assertSame('fiber-b', $this->read($idB, 'owner'));
    }

    // ---- Real concurrency across processes -------------------------------------------------------------------

    public function testConcurrentRequestsFromSeveralProcessesNeverLoseAnUpdate(): void
    {
        $id = $this->seedSession(['count' => 0], realTime: true);
        $workers = 6;
        $iterations = 15;
        $jobs = [];
        for ($i = 0; $i < $workers; $i++) {
            $jobs[] = ['mode' => 'increment', 'id' => $id, 'iterations' => $iterations, 'label' => 'w' . $i];
        }

        foreach ($this->runWorkers($jobs) as $result) {
            self::assertSame(0, $result['code'], $result['err']);
        }
        self::assertSame($workers * $iterations, $this->read($id, 'count', realTime: true));
    }

    public function testAnExpiredOwnerInAnotherProcessCannotOverwriteTheRequestThatTookOver(): void
    {
        $id = $this->seedSession(['writer' => 'seed'], realTime: true);
        $slow = $this->startWorker(['mode' => 'hold', 'id' => $id, 'hold' => 2_500, 'lockTtl' => 500, 'label' => 'slow']);
        $this->awaitLine($slow);
        usleep(900_000);

        $fast = new DistributedSessionStore($this->backend(), new SessionNamespace('concurrency-app'), new DistributedSessionOptions(lockWaitMilliseconds: 5_000));
        $fast->start($this->configuration, $id);
        self::assertSame('seed', $fast->get('writer'));
        $fast->set('writer', 'fast');
        $fast->close();

        $result = $this->finishWorker($slow);
        self::assertSame(3, $result['code'], 'the slow writer must be refused: ' . $result['out'] . $result['err']);
        self::assertSame('fast', $this->read($id, 'writer', realTime: true));
    }

    public function testALockLeftByACrashedProcessExpiresAndTheSessionRecovers(): void
    {
        $id = $this->seedSession(['writer' => 'seed'], realTime: true);
        $crash = $this->runWorkers([['mode' => 'crash', 'id' => $id, 'lockTtl' => 700, 'label' => 'c']]);
        self::assertSame(0, $crash[0]['code'], $crash[0]['err']);

        $started = microtime(true);
        $store = new DistributedSessionStore($this->backend(), new SessionNamespace('concurrency-app'), new DistributedSessionOptions(lockWaitMilliseconds: 10_000));
        $store->start($this->configuration, $id);
        self::assertSame($id, $store->id());
        self::assertSame('seed', $store->get('writer'), 'changes of the crashed request were never written');
        $store->close();
        self::assertLessThan(10.0, microtime(true) - $started);
    }

    public function testConcurrentRegenerationLeavesExactlyOneHeirAndKillsTheOldIdentifier(): void
    {
        $id = $this->seedSession(['origin' => 'seed'], realTime: true);
        $jobs = [];
        for ($i = 0; $i < 5; $i++) {
            $jobs[] = ['mode' => 'rotate', 'id' => $id, 'label' => 'r' . $i];
        }
        $results = $this->runWorkers($jobs);

        $heirs = [];
        $newIds = [];
        foreach ($results as $result) {
            self::assertSame(0, $result['code'], $result['err']);
            $report = json_decode(trim($result['out']), true);
            self::assertIsArray($report);
            self::assertIsString($report['newId'] ?? null);
            $newIds[] = $report['newId'];
            if (($report['sawOriginal'] ?? false) === true) {
                self::assertTrue($report['openedExisting'] ?? false);
                $heirs[] = $report['newId'];
            }
        }
        self::assertCount(1, $heirs, 'only one request inherits the session; the rest find it already rotated');
        self::assertCount(5, array_unique($newIds));
        self::assertSame('seed', $this->read($heirs[0], 'origin', realTime: true));
        self::assertNull($this->read($id, 'origin', realTime: true), 'the old identifier is dead');
    }

    public function testConcurrentDestructionWinsOverARequestStillHoldingTheSession(): void
    {
        $id = $this->seedSession(['user' => 'ana'], realTime: true);
        $holder = $this->startWorker(['mode' => 'hold', 'id' => $id, 'hold' => 2_000, 'lockTtl' => 400, 'label' => 'holder']);
        $this->awaitLine($holder);
        usleep(700_000);

        $logout = new DistributedSessionStore($this->backend(), new SessionNamespace('concurrency-app'), new DistributedSessionOptions(lockWaitMilliseconds: 5_000));
        $logout->start($this->configuration, $id);
        $logout->destroy();

        $result = $this->finishWorker($holder);
        self::assertSame(3, $result['code'], 'the holder must not resurrect a destroyed session');
        self::assertNull($this->read($id, 'user', realTime: true));
    }

    // ---- Helpers --------------------------------------------------------------------------------------------

    protected function store(
        ?SessionNamespace $namespace = null,
        ?DistributedSessionOptions $options = null,
        ?callable $sleeper = null,
    ): DistributedSessionStore {
        return new DistributedSessionStore(
            $this->backend(),
            $namespace ?? new SessionNamespace('app'),
            $options ?? new DistributedSessionOptions(lockTtlMilliseconds: 1_000, lockWaitMilliseconds: 0),
            null,
            $this->clock,
            $sleeper ?? function (int $milliseconds): void {
                $this->clock->advance($milliseconds);
            },
        );
    }

    /** @param array<string, mixed> $attributes */
    protected function seedSession(array $attributes, bool $realTime = false): string
    {
        $store = $realTime
            ? new DistributedSessionStore($this->backend(), new SessionNamespace('concurrency-app'))
            : $this->store();
        $store->start($this->configuration);
        foreach ($attributes as $key => $value) {
            $store->set($key, $value);
        }
        $id = $store->id();
        $store->close();

        return $id;
    }

    protected function read(string $id, string $key, bool $realTime = false): mixed
    {
        $store = $realTime
            ? new DistributedSessionStore($this->backend(), new SessionNamespace('concurrency-app'), new DistributedSessionOptions(lockWaitMilliseconds: 10_000))
            : $this->store(options: new DistributedSessionOptions(lockTtlMilliseconds: 1_000, lockWaitMilliseconds: 5_000));
        $store->start($this->configuration, $id);
        $value = $store->id() === $id ? $store->get($key) : null;
        $store->abort();

        return $value;
    }

    /** @return array{0: string, 1: int} */
    private function seedRecord(string $payload, int $lifetime = 600_000): array
    {
        $backend = $this->backend();
        $key = self::key();
        $owner = self::owner();
        $now = $this->now();
        $backend->create($key, $owner, $now, $now + 1000);
        self::assertTrue($backend->write($key, $owner, 0, $payload, $now, $now + $lifetime));

        return [$key, $now];
    }

    private function now(): int
    {
        return $this->clock->nowMilliseconds();
    }

    private static function key(): string
    {
        return hash('sha256', random_bytes(16));
    }

    private static function owner(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @param list<array<string, mixed>> $jobs
     * @return list<array{code: int, out: string, err: string}>
     */
    private function runWorkers(array $jobs): array
    {
        $running = array_map(fn (array $job): array => $this->startWorker($job), $jobs);

        return array_map(fn (array $worker): array => $this->finishWorker($worker), $running);
    }

    /**
     * Worker output goes to files, not pipes: non-blocking pipe reads are not supported on Windows.
     *
     * @param array<string, mixed> $job
     * @return array{process: resource, outFile: string, errFile: string}
     */
    private function startWorker(array $job): array
    {
        $payload = base64_encode((string) json_encode(['backend' => $this->spec()] + $job));
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-session-worker-' . bin2hex(random_bytes(6));
        $outFile = $base . '.out';
        $errFile = $base . '.err';
        $process = proc_open(
            [PHP_BINARY, self::WORKER, $payload],
            [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('The worker process could not start.');
        }

        return ['process' => $process, 'outFile' => $outFile, 'errFile' => $errFile];
    }

    /** @param array{process: resource, outFile: string, errFile: string} $worker */
    private function awaitLine(array $worker): void
    {
        $deadline = microtime(true) + 20;
        while (!str_contains((string) @file_get_contents($worker['outFile']), "\n")) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('The worker never reported its lock: ' . (string) @file_get_contents($worker['errFile']));
            }
            usleep(5_000);
        }
    }

    /**
     * @param array{process: resource, outFile: string, errFile: string} $worker
     * @return array{code: int, out: string, err: string}
     */
    private function finishWorker(array $worker): array
    {
        $deadline = microtime(true) + 120;
        do {
            $status = proc_get_status($worker['process']);
            if (!$status['running']) {
                break;
            }
            usleep(5_000);
        } while (microtime(true) < $deadline);
        $code = $status['running'] ? -1 : $status['exitcode'];
        if ($code === -1) {
            proc_terminate($worker['process']);
        }
        proc_close($worker['process']);
        $out = (string) @file_get_contents($worker['outFile']);
        $err = (string) @file_get_contents($worker['errFile']);
        foreach ([$worker['outFile'], $worker['errFile']] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if ($code === -1) {
            throw new RuntimeException('A worker process did not finish.');
        }
        $lines = array_values(array_filter(explode("\n", $out), static fn (string $line): bool => trim($line) !== ''));

        return ['code' => $code, 'out' => (string) end($lines), 'err' => $err];
    }
}
