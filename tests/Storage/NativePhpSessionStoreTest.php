<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Storage;

use GouveaTech\Security\Csrf\CsrfProtector;
use GouveaTech\Session\Csrf\SessionCsrfTokenStore;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Exception\SessionIdException;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Http\LazySessionManager;
use GouveaTech\Session\SessionManager;
use GouveaTech\Session\Storage\NativePhpSessionStore;
use GouveaTech\Session\Storage\SessionStoreLifecycleGuard;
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

    public function testLifecycleGuardPreservesNativeCommitAndAbortBehavior(): void
    {
        $configuration = new SessionConfiguration(name: $this->cookieName);
        $guard = new SessionStoreLifecycleGuard(new NativePhpSessionStore());
        $guard->start($configuration);
        $sessionId = $guard->id();
        $guard->set('message', 'persisted');
        $guard->close();
        $guard->close();

        self::assertSame(PHP_SESSION_NONE, session_status());

        $aborted = new SessionStoreLifecycleGuard(new NativePhpSessionStore());
        $aborted->start($configuration, $sessionId);
        $aborted->set('message', 'partial');
        $aborted->abort();
        $aborted->close();

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame('', session_id());

        $verification = new NativePhpSessionStore();
        $verification->start($configuration, $sessionId);
        self::assertSame('persisted', $verification->get('message'));
        $verification->destroy();

        self::assertSame(PHP_SESSION_NONE, session_status());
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

    public function testAbortDiscardsChangesAndNeverRestoresRotatedNativeIdentifier(): void
    {
        $seed = $this->manager();
        $seed->start();
        $seed->set('value', 'committed');
        $oldId = $seed->id();
        $seed->close();

        $failedRequest = $this->manager();
        $failedRequest->start($oldId);
        $failedRequest->set('value', 'partial');
        $failedRequest->regenerate();
        $rotatedId = $failedRequest->id();
        $failedRequest->abort();

        $reopened = $this->manager();
        $reopened->start($oldId);
        self::assertNotSame($oldId, $reopened->id());
        self::assertNull($reopened->get('value'));
        self::assertNotSame($rotatedId, $reopened->id());
        $reopened->invalidate();
    }

    public function testExistingSecurityCsrfTokensPersistInTheManagedNativeSession(): void
    {
        $manager = $this->manager();
        $lazyManager = new LazySessionManager($manager, null);
        $csrf = new CsrfProtector(new SessionCsrfTokenStore($lazyManager));
        $token = $csrf->issueToken();
        self::assertTrue($lazyManager->isStarted());
        $id = $lazyManager->id();

        self::assertTrue($csrf->verify($token));
        self::assertFalse($csrf->verify('invalid'));
        $lazyManager->finishRequest();

        $reopened = $this->manager();
        $reopenedLazy = new LazySessionManager($reopened, $id);
        $sameSecurityStore = new CsrfProtector(new SessionCsrfTokenStore($reopenedLazy));
        self::assertTrue($sameSecurityStore->verify($token));
        $sameSecurityStore->invalidate();
        self::assertFalse($sameSecurityStore->verify($token));
        $reopenedLazy->invalidate();
        $reopenedLazy->finishRequest();
    }

    public function testCorruptNativeSessionPayloadStartsANewEmptySession(): void
    {
        $sessionId = 'CorruptProbe' . bin2hex(random_bytes(8));
        session_name($this->cookieName);
        session_id($sessionId);
        self::assertTrue(session_start(['use_cookies' => 0, 'cache_limiter' => '']));
        $_SESSION['old_value'] = 'must not be recovered';
        self::assertTrue(session_write_close());

        $savePath = session_save_path();
        self::assertIsString($savePath);
        $sessionFile = $savePath . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;
        self::assertNotFalse(file_put_contents($sessionFile, 'corrupt-session-payload'));

        $manager = $this->manager();
        $manager->start($sessionId);

        self::assertNotSame($sessionId, $manager->id());
        self::assertNull($manager->get('old_value'));
        $manager->invalidate();
    }

    public function testCloseRestoresThePreviousSessionGlobalValue(): void
    {
        $previous = $GLOBALS['_SESSION'] ?? null;
        $defined = array_key_exists('_SESSION', $GLOBALS);
        $GLOBALS['_SESSION'] = ['host_application' => 'keep'];

        try {
            $manager = $this->manager();
            $manager->start();
            $manager->set('request_value', 'discard on close');
            $manager->close();

            self::assertSame(['host_application' => 'keep'], $GLOBALS['_SESSION']);
        } finally {
            if ($defined) {
                $GLOBALS['_SESSION'] = $previous;
            } else {
                unset($GLOBALS['_SESSION']);
            }
        }
    }

    public function testCloseUnsetsTheSessionGlobalWhenItWasPreviouslyUndefined(): void
    {
        $previous = $GLOBALS['_SESSION'] ?? null;
        $defined = array_key_exists('_SESSION', $GLOBALS);
        unset($GLOBALS['_SESSION']);

        try {
            $manager = $this->manager();
            $manager->start();
            $manager->set('request_value', 'discard on close');
            $manager->close();

            self::assertFalse(array_key_exists('_SESSION', $GLOBALS));
        } finally {
            if ($defined) {
                $GLOBALS['_SESSION'] = $previous;
            } else {
                unset($GLOBALS['_SESSION']);
            }
        }
    }

    public function testAbortRestoresAnUndefinedSessionGlobalExactly(): void
    {
        $previous = $GLOBALS['_SESSION'] ?? null;
        $defined = array_key_exists('_SESSION', $GLOBALS);
        unset($GLOBALS['_SESSION']);

        try {
            $manager = $this->manager();
            $manager->start();
            $manager->set('request_value', 'discard');
            $manager->abort();

            self::assertFalse(array_key_exists('_SESSION', $GLOBALS));
            self::assertSame(PHP_SESSION_NONE, session_status());
            self::assertSame('', session_id());
        } finally {
            if ($defined) {
                $GLOBALS['_SESSION'] = $previous;
            } else {
                unset($GLOBALS['_SESSION']);
            }
        }
    }

    public function testNativePhpConfigurationAndRotationRequireHeadersNotSent(): void
    {
        foreach (['start', 'regenerate', 'raw-start', 'raw-regenerate'] as $mode) {
            $command = [
                PHP_BINARY,
                __DIR__ . '/../Fixtures/native-headers-sent.php',
                $mode,
            ];
            $pipes = [];
            $process = proc_open(
                $command,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2),
                null,
                ['bypass_shell' => true],
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            self::assertSame(0, $exitCode, $mode . ': ' . $stderr);
            self::assertStringContainsString('body-before-', $stdout);
        }
    }

    public function testNativeStoreFailsClosedOnSessionHandlerExceptions(): void
    {
        $command = [
            PHP_BINARY,
            __DIR__ . '/../Fixtures/native-headers-sent.php',
            'handler-failure',
        ];
        $pipes = [];
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('handler-failure-failed-closed', $stdout);
        self::assertStringNotContainsString('Injected secret storage failure', $stdout . $stderr);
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
