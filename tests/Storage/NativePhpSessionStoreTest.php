<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Storage;

use GouveaTech\Security\Csrf\CsrfProtector;
use GouveaTech\Security\Csrf\NativeSessionCsrfTokenStore;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Exception\SessionIdException;
use GouveaTech\Session\SessionManager;
use GouveaTech\Session\Storage\NativePhpSessionStore;
use GouveaTech\Session\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;

final class NativePhpSessionStoreTest extends TestCase
{
    private string $originalName = 'PHPSESSID';
    private string|false $originalSavePath = false;
    private string $cookieName = 'GTSessTest';

    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        $originalName = session_name();
        if (is_string($originalName)) {
            $this->originalName = $originalName;
        }
        $this->originalSavePath = session_save_path();
        session_save_path(sys_get_temp_dir());
        $_SESSION = [];
        $_COOKIE = [];
        $this->cookieName = 'GTSessTest' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        $_SESSION = [];
        $_COOKIE = [];
        session_id('');
        session_name($this->originalName);
        if ($this->originalSavePath !== false) {
            session_save_path($this->originalSavePath);
        }
        parent::tearDown();
    }

    public function testNativeSessionUsesStrictCookieOnlySettingsAndRegeneratesWithoutLosingData(): void
    {
        $manager = $this->manager();
        $manager->start();
        $firstId = $manager->id();
        $manager->set('message', 'retained');

        self::assertSame('1', ini_get('session.use_strict_mode'));
        self::assertSame('0', ini_get('session.use_cookies'));
        self::assertSame('1', ini_get('session.use_only_cookies'));
        self::assertSame('0', ini_get('session.use_trans_sid'));
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9,-]{1,256}\z/', $firstId);

        $manager->regenerate();
        $secondId = $manager->id();
        self::assertNotSame($firstId, $secondId);
        self::assertSame('retained', $manager->get('message'));
        $manager->close();

        $reopened = $this->manager();
        $reopened->start($secondId);
        self::assertSame('retained', $reopened->get('message'));
        $reopened->invalidate();
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], $_SESSION);
        self::assertSame('', session_id());
        self::assertSame($this->originalName, session_name());
    }

    public function testUnknownClientIdentifierIsRejectedByStrictMode(): void
    {
        $provided = str_repeat('A', 48);
        $manager = $this->manager();
        $manager->start($provided);

        self::assertNotSame($provided, $manager->id());
        $manager->invalidate();
    }

    public function testMalformedIdentifierDoesNotStartNativeSession(): void
    {
        $manager = $this->manager();
        $this->expectException(SessionIdException::class);

        $manager->start('bad/id');
    }

    public function testInvalidationDestroysNativeSessionAndClearsGlobals(): void
    {
        $manager = $this->manager();
        $manager->start();
        $id = $manager->id();
        $manager->set('secret', 'discard');
        $manager->invalidate();

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame('', session_id());
        self::assertSame([], $_SESSION);
        self::assertTrue($manager->isInvalidated());
        $next = $this->manager();
        $next->start($id);
        self::assertNotSame($id, $next->id());
        $next->invalidate();
    }

    public function testExistingSecurityCsrfTokensPersistInTheManagedNativeSession(): void
    {
        $manager = $this->manager();
        $manager->start();
        $id = $manager->id();
        $csrf = new CsrfProtector(new NativeSessionCsrfTokenStore());
        $token = $csrf->issueToken();

        self::assertTrue($csrf->verify($token));
        self::assertFalse($csrf->verify('invalid'));
        $manager->close();

        $reopened = $this->manager();
        $reopened->start($id);
        $sameSecurityStore = new CsrfProtector(new NativeSessionCsrfTokenStore());
        self::assertTrue($sameSecurityStore->verify($token));
        $sameSecurityStore->invalidate();
        self::assertFalse($sameSecurityStore->verify($token));
        $reopened->invalidate();
    }

    private function manager(): SessionManager
    {
        return new SessionManager(
            new NativePhpSessionStore(),
            new SessionConfiguration(
                name: $this->cookieName,
                secure: true,
                httpOnly: true,
                sameSite: 'Strict',
                idleTimeoutSeconds: 120,
                absoluteLifetimeSeconds: 600,
            ),
            new FrozenClock(1700000000),
        );
    }
}
