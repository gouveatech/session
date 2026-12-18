<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionStoreInterface;
use GouveaTech\Session\Exception\SessionIdException;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Support\SessionIdValidator;
use Throwable;

/** Native PHP session adapter. Cookies are emitted by the PSR-15 middleware. */
final class NativePhpSessionStore implements SessionStoreInterface
{
    /** @var array<string, string|false>|null */
    private ?array $previousIni = null;

    private string|false|null $previousName = null;
    private string|false|null $previousId = null;
    private bool $previousSessionDefined = false;
    private mixed $previousSessionValue = null;
    private bool $active = false;
    private bool $discardOnClose = false;

    public function start(SessionConfiguration $configuration, ?string $requestedSessionId = null): void
    {
        if (!function_exists('session_start') || !extension_loaded('session')) {
            throw new SessionStorageException('The PHP session extension is unavailable.');
        }
        if ($this->active || session_status() === PHP_SESSION_ACTIVE) {
            throw new SessionStateException('A PHP session is already active in this process.');
        }
        if (headers_sent()) {
            throw new SessionStateException('The PHP session must be configured before response output is sent.');
        }
        if ($requestedSessionId !== null && !SessionIdValidator::isValid($requestedSessionId)) {
            throw new SessionIdException('The requested session identifier is invalid.');
        }

        $this->captureRuntimeConfiguration();
        try {
            if (session_name($configuration->name) === false) {
                throw new SessionStorageException('The PHP session name could not be configured.');
            }

            $settings = [
                'session.use_strict_mode' => '1',
                'session.use_cookies' => '0',
                'session.use_only_cookies' => '1',
                'session.use_trans_sid' => '0',
                'session.gc_maxlifetime' => (string) $configuration->absoluteLifetimeSeconds,
                'session.cache_limiter' => '',
            ];
            foreach ($settings as $setting => $value) {
                if (ini_set($setting, $value) === false) {
                    throw new SessionStorageException('The PHP session security settings could not be applied.');
                }
            }

            // Session IDs are supplied from the PSR request cookie, never from a URL or stale global.
            $_SESSION = [];
            session_id('');
            if ($requestedSessionId !== null && session_id($requestedSessionId) === false) {
                throw new SessionIdException('The requested session identifier could not be selected.');
            }

            $started = $this->startPhpSession();
            $corruptPayload = $this->isCorruptSessionPayload($started['warnings']);
            if ($started['warnings'] !== [] && !$corruptPayload) {
                throw new SessionStorageException('The native PHP session emitted an unexpected warning.');
            }
            if ($corruptPayload && $started['started'] && session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION = [];
            }
            if (!$started['started'] || session_status() !== PHP_SESSION_ACTIVE) {
                if (!$corruptPayload) {
                    throw new SessionStorageException('The native PHP session could not be started.');
                }

                $_SESSION = [];
                if (session_id('') === false) {
                    throw new SessionStorageException('The corrupt native PHP session could not be discarded.');
                }
                $retry = $this->startPhpSession();
                if (!$retry['started'] || session_status() !== PHP_SESSION_ACTIVE) {
                    throw new SessionStorageException('The native PHP session could not be recovered safely.');
                }
            }
            $this->active = true;

            $sessionId = session_id();
            if (!is_string($sessionId) || !SessionIdValidator::isValid($sessionId)) {
                throw new SessionStorageException('The native PHP session returned an invalid identifier.');
            }
        } catch (Throwable $failure) {
            $this->discardAndRestore();
            if ($failure instanceof SessionIdException) {
                throw $failure;
            }
            throw new SessionStorageException('The native PHP session could not be started securely.');
        }
    }

    public function isActive(): bool
    {
        return $this->active && session_status() === PHP_SESSION_ACTIVE;
    }

    public function id(): string
    {
        $this->assertActive();
        $id = session_id();
        if (!is_string($id) || !SessionIdValidator::isValid($id)) {
            throw new SessionStorageException('The native PHP session identifier is invalid.');
        }

        return $id;
    }

    public function has(string $key): bool
    {
        $this->assertActive();

        return array_key_exists($key, $_SESSION);
    }

    public function get(string $key): mixed
    {
        $this->assertActive();

        return $_SESSION[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertActive();
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->assertActive();
        unset($_SESSION[$key]);
    }

    public function clear(): void
    {
        $this->assertActive();
        $_SESSION = [];
    }

    public function regenerate(): void
    {
        $this->assertActive();
        if (headers_sent()) {
            throw new SessionStateException('The session identifier must rotate before response output is sent.');
        }

        $oldId = session_id();
        if (!is_string($oldId) || !SessionIdValidator::isValid($oldId)) {
            throw new SessionStorageException('The native PHP session identifier is invalid.');
        }
        if (!@session_regenerate_id(true)) {
            throw new SessionStorageException('The native PHP session identifier could not be rotated.');
        }
        $newId = session_id();
        if (!is_string($newId) || !SessionIdValidator::isValid($newId) || hash_equals($oldId, $newId)) {
            throw new SessionStorageException('The native PHP session did not rotate its identifier.');
        }
    }

    public function destroy(): void
    {
        $this->assertActive();
        $_SESSION = [];
        $destroyed = @session_destroy();
        if (!$destroyed) {
            $this->discardOnClose = true;
            try {
                $this->abort();
            } catch (Throwable) {
                throw new SessionStorageException('The native PHP session could not be discarded after invalidation failed.');
            }

            throw new SessionStorageException('The native PHP session could not be invalidated safely.');
        }

        $this->active = false;
        $this->resetGlobals();
        $restored = $this->restoreRuntimeConfiguration();
        if ($restored) {
            $this->discardOnClose = false;
        }

        if (!$restored) {
            throw new SessionStorageException('The native PHP session could not be invalidated safely.');
        }
    }

    public function abort(): void
    {
        if ($this->previousIni === null && !$this->active) {
            return;
        }

        $this->discardOnClose = true;
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (!@session_abort() && session_status() === PHP_SESSION_ACTIVE) {
                throw new SessionStorageException('The active native PHP session could not be aborted safely.');
            }
        }
        $this->active = false;
        $this->resetGlobals();
        $restored = $this->restoreRuntimeConfiguration();

        if (!$restored) {
            throw new SessionStorageException('The native PHP session changes could not be discarded safely.');
        }
        $this->discardOnClose = false;
    }

    public function close(): void
    {
        if ($this->discardOnClose) {
            $this->abort();

            return;
        }
        if (!$this->active) {
            return;
        }

        $saved = @session_write_close();
        if (!$saved && session_status() === PHP_SESSION_ACTIVE) {
            if (!@session_abort() && session_status() === PHP_SESSION_ACTIVE) {
                $this->discardOnClose = true;
                throw new SessionStorageException('The native PHP session could not be aborted after a write failure.');
            }
        }
        $this->active = false;
        $this->resetGlobals();
        $restored = $this->restoreRuntimeConfiguration();

        if (!$saved || !$restored) {
            throw new SessionStorageException('The native PHP session could not be closed safely.');
        }
    }

    private function assertActive(): void
    {
        if (!$this->isActive()) {
            throw new SessionStateException('An active native PHP session is required.');
        }
    }

    private function captureRuntimeConfiguration(): void
    {
        $keys = [
            'session.use_strict_mode',
            'session.use_cookies',
            'session.use_only_cookies',
            'session.use_trans_sid',
            'session.gc_maxlifetime',
            'session.cache_limiter',
        ];
        $this->previousIni = [];
        foreach ($keys as $key) {
            $this->previousIni[$key] = ini_get($key);
        }
        $this->previousName = session_name();
        $this->previousId = session_id();
        $this->previousSessionDefined = array_key_exists('_SESSION', $GLOBALS);
        $this->previousSessionValue = $this->previousSessionDefined ? $GLOBALS['_SESSION'] : null;
    }

    /** @return array{started: bool, warnings: list<string>} */
    private function startPhpSession(): array
    {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            if (($severity & E_WARNING) !== 0) {
                $warnings[] = $message;

                return true;
            }

            return false;
        });

        try {
            $started = session_start();
        } finally {
            restore_error_handler();
        }

        return ['started' => $started, 'warnings' => $warnings];
    }

    /** @param list<string> $warnings */
    private function isCorruptSessionPayload(array $warnings): bool
    {
        $foundCorruption = false;
        foreach ($warnings as $warning) {
            if (str_contains($warning, 'Failed to decode session object. Session has been destroyed')) {
                $foundCorruption = true;

                continue;
            }

            return false;
        }

        return $foundCorruption;
    }

    private function discardAndRestore(): void
    {
        $this->discardOnClose = true;
        try {
            $this->abort();
        } catch (Throwable) {
            // Keep the discard marker and runtime snapshot so a later close retries abort.
        }
    }

    private function resetGlobals(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_id('');
        }

        if ($this->previousSessionDefined) {
            $GLOBALS['_SESSION'] = $this->previousSessionValue;
        } else {
            unset($GLOBALS['_SESSION']);
        }
    }

    private function restoreRuntimeConfiguration(): bool
    {
        if ($this->previousIni === null) {
            return true;
        }

        $restored = $this->previousName !== false;
        if (is_string($this->previousName) && session_status() !== PHP_SESSION_ACTIVE) {
            $restored = @session_name($this->previousName) !== false && $restored;
        }
        if (is_string($this->previousId) && session_status() !== PHP_SESSION_ACTIVE) {
            $restored = @session_id($this->previousId) !== false && $restored;
        } elseif ($this->previousId === false) {
            $restored = false;
        }
        foreach ($this->previousIni ?? [] as $setting => $value) {
            if ($value !== false && ini_set($setting, $value) === false) {
                $restored = false;
            }
        }

        if ($restored) {
            $this->previousIni = null;
            $this->previousName = null;
            $this->previousId = null;
            $this->previousSessionDefined = false;
            $this->previousSessionValue = null;
        }
        return $restored;
    }
}
