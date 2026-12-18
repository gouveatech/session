<?php

declare(strict_types=1);

namespace GouveaTech\Session\Contract;

use GouveaTech\Core\Container\DisposableInterface;
use GouveaTech\Session\Config\SessionConfiguration;

/**
 * Storage for one open session. Implementations must isolate each session ID
 * and serialize changes for an ID from start() through close(). abort() is a
 * discard-only operation: it must never commit changes or restore an identifier
 * invalidated by regeneration or destruction. It must release owned locks and
 * resources, and remain safe to retry if it reports a failure. close() may
 * commit only when no discard was requested; after a failed abort it must never
 * turn pending changes into a commit and must release resources safely.
 */
interface SessionStoreInterface extends DisposableInterface
{
    public function start(SessionConfiguration $configuration, ?string $requestedSessionId = null): void;

    public function isActive(): bool;

    public function id(): string;

    public function has(string $key): bool;

    public function get(string $key): mixed;

    public function set(string $key, mixed $value): void;

    public function remove(string $key): void;

    public function clear(): void;

    public function regenerate(): void;

    public function destroy(): void;

    /**
     * Discard changes and release owned resources without restoring an identifier
     * invalidated by regeneration or destruction. A failed call must remain safe
     * to retry and must not make a later close() commit pending changes.
     */
    public function abort(): void;

    /** Commit only when no abort is pending; otherwise discard and release safely. */
    public function close(): void;
}
