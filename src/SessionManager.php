<?php

declare(strict_types=1);

namespace GouveaTech\Session;

use GouveaTech\Core\Container\DisposableInterface;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\ClockInterface;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Contract\SessionStoreInterface;
use GouveaTech\Session\Exception\SessionAttributeException;
use GouveaTech\Session\Exception\SessionIdException;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Support\SessionIdValidator;
use GouveaTech\Session\Support\SessionValueValidator;
use Throwable;

/** Owns one session for one Core execution scope. */
final class SessionManager implements SessionManagerInterface, DisposableInterface
{
    private const METADATA_KEY = '__gouveatech_session_metadata_v1';
    private const MAX_CLOCK_SKEW_SECONDS = 60;

    private bool $started = false;
    private bool $closed = false;
    private bool $invalidated = false;
    private bool $abortRequested = false;

    public function __construct(
        private readonly SessionStoreInterface $store,
        private readonly SessionConfiguration $configuration,
        private readonly ClockInterface $clock,
    ) {
    }

    public function start(?string $requestedSessionId = null): void
    {
        if ($this->started) {
            return;
        }
        if ($this->closed) {
            throw new SessionStateException('The session scope is already closed.');
        }
        if ($requestedSessionId !== null && !SessionIdValidator::isValid($requestedSessionId)) {
            throw new SessionIdException('The requested session identifier is invalid.');
        }

        try {
            $this->store->start($this->configuration, $requestedSessionId);
            if (!$this->store->isActive() || !SessionIdValidator::isValid($this->store->id())) {
                throw new SessionStorageException('The session store did not open a valid session.');
            }

            $now = $this->clock->now();
            if ($now < 0) {
                throw new SessionStorageException('The session clock returned an invalid time.');
            }

            $metadata = $this->store->get(self::METADATA_KEY);
            $clockSkewAllowance = 0;
            $lastActivityAt = $now;
            if (!$this->store->has(self::METADATA_KEY)) {
                if ($requestedSessionId !== null) {
                    $this->resetAndRegenerate();
                }
                $createdAt = $now;
            } elseif (!is_array($metadata)
                || !isset($metadata['created_at'], $metadata['last_activity_at'])
                || !is_int($metadata['created_at'])
                || !is_int($metadata['last_activity_at'])
                || $metadata['created_at'] < 0
                || $metadata['last_activity_at'] < $metadata['created_at']
                || $metadata['last_activity_at'] - $now > self::MAX_CLOCK_SKEW_SECONDS
                || $metadata['created_at'] - $now > self::MAX_CLOCK_SKEW_SECONDS
                || (array_key_exists('clock_skew_seconds', $metadata)
                    && (!is_int($metadata['clock_skew_seconds'])
                        || $metadata['clock_skew_seconds'] < 0
                        || $metadata['clock_skew_seconds'] > self::MAX_CLOCK_SKEW_SECONDS))
            ) {
                $this->resetAndRegenerate();
                $createdAt = $now;
            } else {
                $createdAt = $metadata['created_at'];
                $lastActivityAt = $metadata['last_activity_at'];
                $clockSkewAllowance = max(
                    $metadata['clock_skew_seconds'] ?? 0,
                    max(0, $createdAt - $now),
                    max(0, $lastActivityAt - $now),
                );
                $effectiveNow = $now > PHP_INT_MAX - $clockSkewAllowance
                    ? PHP_INT_MAX
                    : $now + $clockSkewAllowance;
                $idleExpired = ($effectiveNow - $lastActivityAt) >= $this->configuration->idleTimeoutSeconds;
                $absoluteExpired = ($effectiveNow - $createdAt) >= $this->configuration->absoluteLifetimeSeconds;
                if ($idleExpired || $absoluteExpired) {
                    $this->resetAndRegenerate();
                    $createdAt = $now;
                    $lastActivityAt = $now;
                    $clockSkewAllowance = 0;
                }
            }

            $this->store->set(self::METADATA_KEY, [
                'created_at' => $createdAt,
                'last_activity_at' => max($now, $lastActivityAt),
                'clock_skew_seconds' => $clockSkewAllowance,
            ]);
            $this->started = true;
        } catch (SessionIdException $failure) {
            $this->cleanupAfterFailure();
            throw $failure;
        } catch (Throwable) {
            $this->cleanupAfterFailure();
            throw new SessionStorageException('The session could not be started securely.');
        }
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function isInvalidated(): bool
    {
        return $this->invalidated;
    }

    public function id(): string
    {
        $this->assertStarted();

        try {
            $id = $this->store->id();
        } catch (Throwable) {
            throw new SessionStorageException('The session identifier is unavailable.');
        }

        if (!SessionIdValidator::isValid($id)) {
            throw new SessionStorageException('The session store returned an invalid identifier.');
        }

        return $id;
    }

    public function has(string $key): bool
    {
        $this->assertStarted();
        $this->assertAttributeKey($key);

        try {
            return $this->store->has($key);
        } catch (Throwable) {
            throw new SessionStorageException('The session attribute could not be read.');
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->assertStarted();
        $this->assertAttributeKey($key);

        try {
            return $this->store->has($key) ? $this->store->get($key) : $default;
        } catch (Throwable) {
            throw new SessionStorageException('The session attribute could not be read.');
        }
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertStarted();
        $this->assertAttributeKey($key);
        if (!SessionValueValidator::isValid($value)) {
            throw new SessionAttributeException('The session attribute value is not supported.');
        }

        try {
            $this->store->set($key, $value);
        } catch (Throwable) {
            throw new SessionStorageException('The session attribute could not be stored.');
        }
    }

    public function remove(string $key): void
    {
        $this->assertStarted();
        $this->assertAttributeKey($key);

        try {
            $this->store->remove($key);
        } catch (Throwable) {
            throw new SessionStorageException('The session attribute could not be removed.');
        }
    }

    public function regenerate(): void
    {
        $this->assertStarted();
        $oldId = $this->id();

        try {
            $this->store->regenerate();
            $newId = $this->store->id();
        } catch (Throwable) {
            throw new SessionStorageException('The session identifier could not be regenerated.');
        }

        if (!SessionIdValidator::isValid($newId) || hash_equals($oldId, $newId)) {
            throw new SessionStorageException('The session store did not rotate the identifier.');
        }
    }

    public function invalidate(): void
    {
        $this->assertStarted();

        try {
            $this->store->destroy();
            $this->invalidated = true;
        } catch (Throwable) {
            $this->abortRequested = true;
            try {
                $this->store->abort();
                $this->abortRequested = false;
            } catch (Throwable) {
                // Keep the abort pending so scope disposal retries without committing.
            }
            throw new SessionStorageException('The session could not be invalidated.');
        } finally {
            $this->started = false;
            $this->closed = true;
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            if ($this->abortRequested) {
                try {
                    $this->store->abort();
                    $this->abortRequested = false;
                } catch (Throwable) {
                    throw new SessionStorageException('The session changes could not be discarded safely.');
                }
            }

            return;
        }

        try {
            if ($this->store->isActive()) {
                $this->store->close();
            }
        } catch (Throwable) {
            throw new SessionStorageException('The session could not be closed safely.');
        } finally {
            $this->started = false;
            $this->closed = true;
        }
    }

    public function abort(): void
    {
        if ($this->closed && !$this->abortRequested) {
            return;
        }

        $this->abortRequested = true;
        try {
            $this->store->abort();
            $this->abortRequested = false;
        } catch (Throwable $failure) {
            throw new SessionStorageException('The session changes could not be discarded safely.', 0, $failure);
        } finally {
            $this->started = false;
            $this->closed = true;
        }
    }

    private function resetAndRegenerate(): void
    {
        $oldId = $this->store->id();
        $this->store->clear();
        $this->store->regenerate();
        $newId = $this->store->id();
        if (!SessionIdValidator::isValid($newId) || hash_equals($oldId, $newId)) {
            throw new SessionStorageException('The session store did not rotate the identifier.');
        }
    }

    private function cleanupAfterFailure(): void
    {
        $this->abortRequested = true;
        try {
            $this->store->abort();
            $this->abortRequested = false;
        } catch (Throwable) {
            // Never commit a failed start as a fallback for a failed abort.
        }
        $this->started = false;
        $this->closed = true;
    }

    private function assertStarted(): void
    {
        if (!$this->started || $this->closed) {
            throw new SessionStateException('An active session is required for this operation.');
        }
    }

    private function assertAttributeKey(string $key): void
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_.:-]{0,127}\z/D', $key) !== 1
            || str_starts_with($key, '__gouveatech_')
        ) {
            throw new SessionAttributeException('The session attribute name is invalid.');
        }
    }
}
