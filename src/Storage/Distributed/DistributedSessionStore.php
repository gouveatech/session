<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Distributed;

use Closure;
use GouveaTech\Session\Clock\SystemClock;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\MillisecondClockInterface;
use GouveaTech\Session\Contract\SessionBackendInterface;
use GouveaTech\Session\Contract\SessionPayloadCodecInterface;
use GouveaTech\Session\Contract\SessionStoreInterface;
use GouveaTech\Session\Exception\SessionAttributeException;
use GouveaTech\Session\Exception\SessionCodecException;
use GouveaTech\Session\Exception\SessionConfigurationException;
use GouveaTech\Session\Exception\SessionConflictException;
use GouveaTech\Session\Exception\SessionException;
use GouveaTech\Session\Exception\SessionLockTimeoutException;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Storage\Codec\SerializedPayloadCodec;
use GouveaTech\Session\Support\SessionValueValidator;
use Throwable;

/**
 * Session store for several application servers sharing Redis or a SQL database.
 *
 * One request owns a session at a time: start() takes the record lock (waiting while another request holds
 * it), and close() writes the attributes and releases the lock in one atomic, fenced operation. A request
 * whose lease expired and was taken over can no longer write; it gets SessionConflictException and its
 * changes are discarded. Unknown, expired or malformed identifiers never become sessions (strict mode): a
 * fresh random identifier is issued instead. Identifiers are stored only as namespaced SHA-256 keys.
 *
 * One instance serves one request (one Core execution scope). It keeps no global or static state.
 */
final class DistributedSessionStore implements SessionStoreInterface
{
    private const ID_PATTERN = '/\A[0-9a-f]{64}\z/D';
    private const ATTRIBUTE_KEY_PATTERN = '/\A[A-Za-z_][A-Za-z0-9_.:-]{0,127}\z/D';

    private readonly SessionPayloadCodecInterface $codec;
    private readonly MillisecondClockInterface $clock;
    /** @var Closure(): mixed */
    private readonly Closure $namespaceResolver;
    /** @var Closure(int): void */
    private readonly Closure $sleeper;

    private bool $active = false;
    private bool $discardPending = false;
    private ?SessionNamespace $namespace = null;
    private ?SessionConfiguration $configuration = null;
    private ?string $sessionId = null;
    private ?string $storageKey = null;
    private ?string $owner = null;
    private int $version = 0;
    private int $lockExpiresAt = 0;
    /** @var array<string, mixed> */
    private array $attributes = [];

    /**
     * @param SessionNamespace|callable $namespace fixed namespace, or a resolver called once per start() that
     *        returns a SessionNamespace (for example from the current tenant); any other result is refused
     * @param (callable(int): void)|null $sleeper pause used while waiting for a lock, in milliseconds
     */
    public function __construct(
        private readonly SessionBackendInterface $backend,
        SessionNamespace|callable $namespace,
        private readonly DistributedSessionOptions $options = new DistributedSessionOptions(),
        ?SessionPayloadCodecInterface $codec = null,
        ?MillisecondClockInterface $clock = null,
        ?callable $sleeper = null,
    ) {
        $this->namespaceResolver = $namespace instanceof SessionNamespace
            ? static fn (): SessionNamespace => $namespace
            : Closure::fromCallable($namespace);
        $this->codec = $codec ?? new SerializedPayloadCodec();
        $this->clock = $clock ?? new SystemClock();
        $this->sleeper = $sleeper === null
            ? static function (int $milliseconds): void {
                usleep($milliseconds * 1000);
            }
            : Closure::fromCallable($sleeper);
    }

    public function start(SessionConfiguration $configuration, ?string $requestedSessionId = null): void
    {
        if ($this->active || $this->discardPending) {
            throw new SessionStateException('The distributed session store is already in use.');
        }

        $namespace = ($this->namespaceResolver)();
        if (!$namespace instanceof SessionNamespace) {
            throw new SessionConfigurationException('The session namespace resolver must return a SessionNamespace.');
        }

        $this->namespace = $namespace;
        $this->configuration = $configuration;
        $this->owner = bin2hex(random_bytes(16));
        $this->attributes = [];
        try {
            $opened = $requestedSessionId !== null
                && preg_match(self::ID_PATTERN, $requestedSessionId) === 1
                && $this->openExisting($requestedSessionId);
            if (!$opened) {
                $this->openNew();
            }
            $this->active = true;
        } catch (Throwable $failure) {
            $this->releaseAfterFailedStart();
            if ($failure instanceof SessionException) {
                throw $failure;
            }
            throw new SessionStorageException('The distributed session could not be started.', 0, $failure);
        }
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function id(): string
    {
        $this->assertActive();

        return (string) $this->sessionId;
    }

    public function has(string $key): bool
    {
        $this->assertActive();
        $this->keepLock();

        return array_key_exists($key, $this->attributes);
    }

    public function get(string $key): mixed
    {
        $this->assertActive();
        $this->keepLock();

        return $this->attributes[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertActive();
        if (preg_match(self::ATTRIBUTE_KEY_PATTERN, $key) !== 1) {
            throw new SessionAttributeException('The session attribute name is invalid.');
        }
        if (!SessionValueValidator::isValid($value)) {
            throw new SessionAttributeException('The session attribute value is not supported.');
        }
        $this->keepLock();
        $this->attributes[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->assertActive();
        $this->keepLock();
        unset($this->attributes[$key]);
    }

    public function clear(): void
    {
        $this->assertActive();
        $this->keepLock();
        $this->attributes = [];
    }

    /**
     * Issue a new identifier and delete the old record at once. A concurrent request still using the old
     * identifier can no longer write it, and the old identifier is never restored, even by abort().
     */
    public function regenerate(): void
    {
        $this->assertActive();
        $this->keepLock();
        $namespace = $this->requireNamespace();
        $owner = (string) $this->owner;
        $oldKey = (string) $this->storageKey;

        $newId = self::newIdentifier();
        $newKey = $namespace->storageKey($newId);
        $now = $this->now();
        $lockExpiresAt = $now + $this->options->lockTtlMilliseconds;
        try {
            $this->backend->create($newKey, $owner, $now, $lockExpiresAt);
        } catch (Throwable $failure) {
            throw new SessionStorageException('The session identifier could not be rotated.', 0, $failure);
        }

        try {
            $this->backend->delete($oldKey);
        } catch (Throwable $failure) {
            try {
                $this->backend->release($newKey, $owner);
            } catch (Throwable) {
                // The unwritten record expires with its lease.
            }
            throw new SessionStorageException('The previous session identifier could not be invalidated.', 0, $failure);
        }

        $this->sessionId = $newId;
        $this->storageKey = $newKey;
        $this->version = 0;
        $this->lockExpiresAt = $lockExpiresAt;
    }

    /** Delete the record whoever holds its lock: a request still using it can no longer write it back. */
    public function destroy(): void
    {
        $this->assertActive();
        try {
            $this->backend->delete((string) $this->storageKey);
        } catch (Throwable $failure) {
            $this->active = false;
            $this->discardPending = true;
            try {
                $this->abort();
            } catch (Throwable) {
                // Keep the discard pending; the lease expires if release keeps failing.
            }
            throw new SessionStorageException('The distributed session could not be destroyed.', 0, $failure);
        }

        $this->resetState();
    }

    public function abort(): void
    {
        if (!$this->active && !$this->discardPending) {
            return;
        }

        $this->active = false;
        $this->discardPending = true;
        if ($this->storageKey !== null && $this->owner !== null) {
            try {
                $this->backend->release($this->storageKey, $this->owner);
            } catch (Throwable $failure) {
                throw new SessionStorageException('The distributed session lock could not be released.', 0, $failure);
            }
        }

        $this->resetState();
    }

    public function close(): void
    {
        if ($this->discardPending) {
            $this->abort();

            return;
        }
        if (!$this->active) {
            return;
        }

        $context = new SessionPayloadContext($this->requireNamespace(), (string) $this->storageKey);
        try {
            $payload = $this->codec->encode($this->attributes, $context);
            if (strlen($payload) > $this->options->maxPayloadBytes) {
                throw new SessionCodecException('The session payload exceeds the configured limit.');
            }
        } catch (Throwable $failure) {
            $this->discardAfterFailedClose();
            if ($failure instanceof SessionCodecException) {
                throw $failure;
            }
            throw new SessionCodecException('The session payload could not be encoded.', 0, $failure);
        }

        $now = $this->now();
        $configuration = $this->configuration ?? throw new SessionStateException('The session configuration is unavailable.');
        $lifetime = ($configuration->idleTimeoutSeconds + $this->options->expiryMarginSeconds) * 1000;
        try {
            $written = $this->backend->write(
                (string) $this->storageKey,
                (string) $this->owner,
                $this->version,
                $payload,
                $now,
                $now + $lifetime,
            );
        } catch (Throwable $failure) {
            $this->discardAfterFailedClose();
            throw new SessionStorageException('The distributed session could not be written.', 0, $failure);
        }

        if (!$written) {
            $this->discardAfterFailedClose();
            throw new SessionConflictException(
                'The session was changed, rotated or destroyed by another request; pending changes were discarded.',
            );
        }

        $this->resetState();
    }

    private function openExisting(string $sessionId): bool
    {
        $namespace = $this->requireNamespace();
        $key = $namespace->storageKey($sessionId);
        $attempt = $this->acquire($key);
        if ($attempt->status !== LockStatus::Locked) {
            return false;
        }

        $this->storageKey = $key;
        $this->sessionId = $sessionId;
        $this->version = $attempt->version;
        $payload = (string) $attempt->payload;
        try {
            if (strlen($payload) > $this->options->maxPayloadBytes) {
                throw new SessionCodecException('The stored session payload exceeds the configured limit.');
            }
            $this->attributes = $this->codec->decode($payload, new SessionPayloadContext($namespace, $key));
        } catch (SessionCodecException) {
            // A corrupt, oversized or foreign payload is discarded, never partially trusted.
            $this->backend->delete($key);
            $this->storageKey = null;
            $this->sessionId = null;
            $this->version = 0;
            $this->attributes = [];

            return false;
        }

        return true;
    }

    private function openNew(): void
    {
        $sessionId = self::newIdentifier();
        $key = $this->requireNamespace()->storageKey($sessionId);
        $now = $this->now();
        $lockExpiresAt = $now + $this->options->lockTtlMilliseconds;
        $this->backend->create($key, (string) $this->owner, $now, $lockExpiresAt);
        $this->storageKey = $key;
        $this->sessionId = $sessionId;
        $this->version = 0;
        $this->lockExpiresAt = $lockExpiresAt;
        $this->attributes = [];
    }

    private function acquire(string $key): LockAttempt
    {
        $deadline = $this->now() + $this->options->lockWaitMilliseconds;
        while (true) {
            $now = $this->now();
            $lockExpiresAt = $now + $this->options->lockTtlMilliseconds;
            $attempt = $this->backend->lock($key, (string) $this->owner, $now, $lockExpiresAt);
            if ($attempt->status !== LockStatus::Busy) {
                if ($attempt->status === LockStatus::Locked) {
                    $this->lockExpiresAt = $lockExpiresAt;
                }

                return $attempt;
            }
            if ($now >= $deadline) {
                throw new SessionLockTimeoutException('The session is locked by another request.');
            }
            ($this->sleeper)(max(1, min($this->options->retryIntervalMilliseconds, $deadline - $now)));
        }
    }

    /** Renew after half the lease only while it is still valid; expired or superseded ownership fails closed. */
    private function keepLock(): void
    {
        $now = $this->now();
        if ($now < $this->lockExpiresAt - intdiv($this->options->lockTtlMilliseconds, 2)) {
            return;
        }

        $lockExpiresAt = $now + $this->options->lockTtlMilliseconds;
        try {
            $renewed = $this->backend->renew((string) $this->storageKey, (string) $this->owner, $now, $lockExpiresAt);
        } catch (Throwable $failure) {
            throw new SessionStorageException('The session lock lease could not be renewed.', 0, $failure);
        }
        if (!$renewed) {
            $this->active = false;
            $this->discardPending = true;
            throw new SessionConflictException('The session lock was taken over by another request.');
        }
        $this->lockExpiresAt = $lockExpiresAt;
    }

    private function discardAfterFailedClose(): void
    {
        $this->active = false;
        $this->discardPending = true;
        try {
            $this->abort();
        } catch (Throwable) {
            // The discard stays pending for a retry; the lease expires otherwise.
        }
    }

    private function releaseAfterFailedStart(): void
    {
        if ($this->storageKey !== null && $this->owner !== null) {
            try {
                $this->backend->release($this->storageKey, $this->owner);
            } catch (Throwable) {
                // The lease expires on its own; nothing was written.
            }
        }
        $this->resetState();
    }

    private function resetState(): void
    {
        $this->active = false;
        $this->discardPending = false;
        $this->sessionId = null;
        $this->storageKey = null;
        $this->owner = null;
        $this->version = 0;
        $this->lockExpiresAt = 0;
        $this->attributes = [];
    }

    private function requireNamespace(): SessionNamespace
    {
        return $this->namespace ?? throw new SessionStateException('The session namespace is unavailable.');
    }

    private function assertActive(): void
    {
        if (!$this->active || $this->sessionId === null || $this->storageKey === null || $this->owner === null) {
            throw new SessionStateException('An active distributed session is required.');
        }
    }

    private function now(): int
    {
        $now = $this->clock->nowMilliseconds();
        if ($now < 0 || $now > PHP_INT_MAX - 31_622_400_000) {
            throw new SessionStorageException('The session clock returned an invalid time.');
        }

        return $now;
    }

    private static function newIdentifier(): string
    {
        return bin2hex(random_bytes(32));
    }
}
