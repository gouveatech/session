<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Exception\SessionAttributeException;
use GouveaTech\Session\Exception\SessionIdException;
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

    private function manager(MemorySessionState $state, FrozenClock $clock): SessionManager
    {
        return new SessionManager(
            new MemorySessionStore($state),
            new SessionConfiguration(idleTimeoutSeconds: 10, absoluteLifetimeSeconds: 30),
            $clock,
        );
    }
}
