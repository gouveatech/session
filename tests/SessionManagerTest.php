<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\ClockInterface;
use GouveaTech\Session\Exception\SessionAttributeException;
use GouveaTech\Session\Exception\SessionIdException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\SessionManager;
use GouveaTech\Session\Tests\Support\FrozenClock;
use GouveaTech\Session\Tests\Support\MemorySessionState;
use GouveaTech\Session\Tests\Support\MemorySessionStore;
use PHPUnit\Framework\TestCase;

final class SessionManagerTest extends TestCase
{
    public function testAttributesSurviveIdentifierRotationAndCanBeRemoved(): void
    {
        $state = new MemorySessionState();
        $manager = $this->manager($state, new FrozenClock(1000));
        $manager->start();
        $oldId = $manager->id();
        $manager->set('cart_count', 3);
        $manager->set('nullable', null);

        $manager->regenerate();

        self::assertNotSame($oldId, $manager->id());
        self::assertSame(3, $manager->get('cart_count'));
        self::assertTrue($manager->has('nullable'));
        self::assertSame('fallback', $manager->get('missing', 'fallback'));
        $manager->remove('cart_count');
        self::assertFalse($manager->has('cart_count'));
        $manager->close();
    }

    public function testIdleExpirationRotatesAndClearsOldAttributes(): void
    {
        $state = new MemorySessionState();
        $clock = new FrozenClock(1000);
        $first = $this->manager($state, $clock);
        $first->start();
        $first->set('private_value', 'must be discarded');
        $oldId = $first->id();
        $first->close();

        $clock->advance(10);
        $second = $this->manager($state, $clock);
        $second->start($oldId);

        self::assertNotSame($oldId, $second->id());
        self::assertNull($second->get('private_value'));
        $second->close();
    }

    public function testAbsoluteExpirationAppliesEvenWhenTheSessionIsActive(): void
    {
        $state = new MemorySessionState();
        $clock = new FrozenClock(1000);
        $first = $this->manager($state, $clock);
        $first->start();
        $oldId = $first->id();
        $first->set('value', 'old');
        $first->close();

        foreach ([8, 8, 8] as $seconds) {
            $clock->advance($seconds);
            $active = $this->manager($state, $clock);
            $active->start($oldId);
            $active->close();
        }

        $clock->advance(6);
        $expired = $this->manager($state, $clock);
        $expired->start($oldId);

        self::assertNotSame($oldId, $expired->id());
        self::assertNull($expired->get('value'));
        $expired->close();
    }

    public function testInvalidSessionIdentifierIsRejectedBeforeStorageOpens(): void
    {
        $state = new MemorySessionState();
        $manager = $this->manager($state, new FrozenClock(1000));

        try {
            $manager->start('bad/id');
            self::fail('Invalid session identifier was accepted.');
        } catch (SessionIdException) {
            self::assertSame([], $state->sessions);
        }
        $manager->close();
    }

    public function testObjectsAndResourcesAreNotStoredInNativeSessionPayloads(): void
    {
        $manager = $this->manager(new MemorySessionState(), new FrozenClock(1000));
        $manager->start();

        $this->expectException(SessionAttributeException::class);
        $manager->set('object', new \stdClass());
    }

    public function testInvalidationDestroysStoreAndIsIdempotentOnClose(): void
    {
        $state = new MemorySessionState();
        $manager = $this->manager($state, new FrozenClock(1000));
        $manager->start();
        $manager->set('value', 'secret');
        $id = $manager->id();

        $manager->invalidate();

        self::assertTrue($manager->isInvalidated());
        self::assertArrayNotHasKey($id, $state->sessions);
        $manager->close();
        self::assertFalse($manager->isStarted());
    }

    public function testFailedInvalidationAbortsPartialChangesWithoutRestoringDestroyedState(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration(idleTimeoutSeconds: 10, absoluteLifetimeSeconds: 30);
        $seed = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $seed->start();
        $seed->set('value', 'original');
        $id = $seed->id();
        $seed->close();
        $original = $state->sessions[$id];

        $state->failDestroys = true;
        $failing = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $failing->start($id);
        $failing->set('value', 'partial');

        try {
            $failing->invalidate();
            self::fail('The injected destroy failure was not reported.');
        } catch (SessionStorageException) {
            self::assertSame($original, $state->sessions[$id]);
            self::assertFalse($failing->isInvalidated());
        }
    }

    public function testAbortRestoresOrdinaryChangesButNeverRestoresRotatedOrInvalidatedSessions(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration(idleTimeoutSeconds: 10, absoluteLifetimeSeconds: 30);
        $seed = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $seed->start();
        $seed->set('value', 'original');
        $oldId = $seed->id();
        $seed->close();
        $originalData = $state->sessions[$oldId];

        $ordinary = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $ordinary->start($oldId);
        $ordinary->set('value', 'partial');
        $ordinary->abort();
        self::assertSame($originalData, $state->sessions[$oldId]);

        $rotated = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $rotated->start($oldId);
        $rotated->set('value', 'partial-after-rotation');
        $rotated->regenerate();
        $newId = $rotated->id();
        $rotated->abort();
        self::assertArrayNotHasKey($oldId, $state->sessions);
        self::assertArrayNotHasKey($newId, $state->sessions);

        $fresh = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $fresh->start();
        $invalidatedId = $fresh->id();
        $fresh->close();

        $invalidated = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $invalidated->start($invalidatedId);
        $invalidated->invalidate();
        $invalidated->abort();
        self::assertTrue($invalidated->isInvalidated());
        self::assertArrayNotHasKey($invalidatedId, $state->sessions);
    }

    public function testClockAndStoreFailuresAbortWithoutDestroyingExistingSessions(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration(idleTimeoutSeconds: 10, absoluteLifetimeSeconds: 30);
        $seed = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $seed->start();
        $seed->set('value', 'preserve');
        $id = $seed->id();
        $seed->close();

        $failingClock = new class implements ClockInterface {
            public function now(): int
            {
                throw new \RuntimeException('Injected clock failure.');
            }
        };
        $clockFailure = new SessionManager(new MemorySessionStore($state), $configuration, $failingClock);
        try {
            $clockFailure->start($id);
            self::fail('The injected clock failure was not reported.');
        } catch (SessionStorageException) {
            self::assertArrayHasKey($id, $state->sessions);
            self::assertSame('preserve', $state->sessions[$id]['value']);
        }

        $state->failReads = true;
        $storeFailure = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        try {
            $storeFailure->start($id);
            self::fail('The injected store read failure was not reported.');
        } catch (SessionStorageException) {
            self::assertArrayHasKey($id, $state->sessions);
            self::assertSame('preserve', $state->sessions[$id]['value']);
        } finally {
            $state->failReads = false;
        }
    }

    public function testFailedAbortNeverFallsBackToCommittingTheSession(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration(idleTimeoutSeconds: 10, absoluteLifetimeSeconds: 30);
        $seed = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $seed->start();
        $seed->set('value', 'preserve');
        $id = $seed->id();
        $seed->close();
        $original = $state->sessions[$id];
        $state->failAborts = true;

        $failingClock = new class implements ClockInterface {
            public function now(): int
            {
                throw new \RuntimeException('Injected clock failure.');
            }
        };
        $failed = new SessionManager(new MemorySessionStore($state), $configuration, $failingClock);

        try {
            $failed->start($id);
            self::fail('The injected clock failure was not reported.');
        } catch (SessionStorageException) {
            self::assertSame($original, $state->sessions[$id]);
            self::assertSame(1, $state->closeCalls);
            self::assertSame(1, $state->abortCalls);
        }

        $state->failAborts = false;
        $failed->close();
        self::assertSame($original, $state->sessions[$id]);
        self::assertSame(1, $state->closeCalls);
        self::assertSame(2, $state->abortCalls);
    }

    public function testBoundedClockSkewIsRememberedAndDoesNotExtendExpiration(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration(idleTimeoutSeconds: 1000, absoluteLifetimeSeconds: 5000);
        $seed = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $seed->start();
        $seed->set('value', 'discard at idle timeout');
        $id = $seed->id();
        $seed->close();

        $slowNode = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(950));
        $slowNode->start($id);
        self::assertSame($id, $slowNode->id());
        $slowNode->close();

        $atIdleLimit = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1950));
        $atIdleLimit->start($id);
        self::assertNotSame($id, $atIdleLimit->id());
        self::assertNull($atIdleLimit->get('value'));
        $atIdleLimit->close();
    }

    public function testAbsoluteExpirationUsesObservedClockSkewAllowance(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration(idleTimeoutSeconds: 1500, absoluteLifetimeSeconds: 2000);
        $seed = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $seed->start();
        $seed->set('value', 'absolute expiry');
        $id = $seed->id();
        $seed->close();

        $slowNode = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(950));
        $slowNode->start($id);
        $slowNode->close();

        $middleRequest = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1940));
        $middleRequest->start($id);
        $middleRequest->close();

        $atAbsoluteLimit = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(2950));
        $atAbsoluteLimit->start($id);
        self::assertNotSame($id, $atAbsoluteLimit->id());
        self::assertNull($atAbsoluteLimit->get('value'));
        $atAbsoluteLimit->close();
    }

    public function testClockSkewBeyondTheBoundResetsTheSession(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration(idleTimeoutSeconds: 100, absoluteLifetimeSeconds: 500);
        $seed = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $seed->start();
        $seed->set('value', 'must reset');
        $id = $seed->id();
        $seed->close();
        $metadata = $state->sessions[$id]['__gouveatech_session_metadata_v1'] ?? null;
        if (!is_array($metadata)) {
            self::fail('The seeded session metadata is unavailable.');
        }
        $metadata['last_activity_at'] = 1061;
        $state->sessions[$id]['__gouveatech_session_metadata_v1'] = $metadata;

        $driftedNode = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $driftedNode->start($id);

        self::assertNotSame($id, $driftedNode->id());
        self::assertNull($driftedNode->get('value'));
        $driftedNode->close();
    }

    private function manager(MemorySessionState $state, FrozenClock $clock): SessionManager
    {
        return new SessionManager(
            new MemorySessionStore($state),
            new SessionConfiguration(idleTimeoutSeconds: 10, absoluteLifetimeSeconds: 30),
            $clock,
        );
    }
}
