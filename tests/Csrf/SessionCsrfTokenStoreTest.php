<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Csrf;

use GouveaTech\Security\Csrf\CsrfProtector;
use GouveaTech\Security\Csrf\NativeSessionCsrfTokenStore;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Csrf\SessionCsrfTokenStore;
use GouveaTech\Session\SessionManager;
use GouveaTech\Session\Storage\Distributed\DistributedSessionOptions;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;
use GouveaTech\Session\Tests\Support\FrozenClock;
use GouveaTech\Session\Tests\Support\ManualClock;
use GouveaTech\Session\Tests\Support\MemorySessionState;
use GouveaTech\Session\Tests\Support\MemorySessionStore;
use GouveaTech\Session\Tests\Support\ScriptedBackend;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Regression: the adapter used to read $_SESSION directly and failed with every non-native store. */
final class SessionCsrfTokenStoreTest extends TestCase
{
    public function testTokensWorkWithACustomStoreAcrossRequests(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration();
        $first = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1_000));
        $token = (new CsrfProtector(new SessionCsrfTokenStore($first)))->issueToken();
        $id = $first->id();
        $first->close();

        $second = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1_000));
        $second->start($id);
        $protector = new CsrfProtector(new SessionCsrfTokenStore($second));
        self::assertTrue($protector->verify($token));
        self::assertFalse($protector->verify(str_repeat('A', 43)));
        self::assertIsArray($second->get(NativeSessionCsrfTokenStore::DEFAULT_SESSION_KEY), 'same attribute as the native store');
        $second->close();
    }

    public function testTokensWorkWithTheDistributedStoreAndSurviveIdentifierRotation(): void
    {
        $backend = new ScriptedBackend();
        $clock = new ManualClock();
        $configuration = new SessionConfiguration();
        $store = static fn (): DistributedSessionStore => new DistributedSessionStore($backend, new SessionNamespace('app'), new DistributedSessionOptions(lockWaitMilliseconds: 0), null, $clock);

        $manager = new SessionManager($store(), $configuration, $clock);
        $token = (new CsrfProtector(new SessionCsrfTokenStore($manager)))->issueToken();
        $manager->regenerate();
        $id = $manager->id();
        $manager->close();

        $next = new SessionManager($store(), $configuration, $clock);
        $next->start($id);
        self::assertTrue((new CsrfProtector(new SessionCsrfTokenStore($next)))->verify($token));
        $next->close();
    }

    public function testExpiredTokensArePrunedAndTheEarliestExpiringIsEvictedAtTheLimit(): void
    {
        $manager = new SessionManager(new MemorySessionStore(new MemorySessionState()), new SessionConfiguration(), new FrozenClock(1_000));
        $store = new SessionCsrfTokenStore($manager);
        $tokens = [];
        for ($i = 0; $i < 3; $i++) {
            $tokens[$i] = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        }
        $store->add($tokens[0], 100, 10, 5);
        $store->add($tokens[1], 300, 10, 5);
        $store->add($tokens[2], 200, 150, 1);

        self::assertSame([$tokens[2] => 200], $store->all());
        $manager->set(NativeSessionCsrfTokenStore::DEFAULT_SESSION_KEY, ['bad' => 1, $tokens[1] => 'not-int', $tokens[0] => 50]);
        self::assertSame([$tokens[0] => 50], $store->all(), 'malformed stored entries are ignored');

        $store->clear();
        self::assertSame([], $store->all());
    }

    public function testRejectsInvalidKeysAndStorageRequests(): void
    {
        $manager = new SessionManager(new MemorySessionStore(new MemorySessionState()), new SessionConfiguration(), new FrozenClock(1_000));
        foreach (['', 'bad key', '__gouveatech_reserved', '1digit'] as $key) {
            try {
                new SessionCsrfTokenStore($manager, $key);
                self::fail('Invalid key accepted: ' . $key);
            } catch (InvalidArgumentException) {
            }
        }

        $store = new SessionCsrfTokenStore($manager);
        $valid = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        foreach ([['short', 100, 10, 5], [$valid, 10, 10, 5], [$valid, 100, 10, 0], [$valid, 100, 10, CsrfProtector::MAX_TOKENS + 1]] as [$token, $expires, $now, $max]) {
            try {
                $store->add($token, $expires, $now, $max);
                self::fail('Invalid storage request accepted.');
            } catch (InvalidArgumentException) {
            }
        }
        self::assertSame([], $store->all());
    }
}
