<?php

declare(strict_types=1);

namespace GouveaTech\Session\Contract;

use GouveaTech\Core\Container\DisposableInterface;
use GouveaTech\Session\Config\SessionConfiguration;

/**
 * Storage for one open session. Implementations must isolate each session ID
 * and serialize changes for an ID from start() through close(). abort() must
 * discard uncommitted changes; it must never restore an identifier already
 * invalidated by regeneration or destruction.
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

    /** Discard changes without restoring an identifier invalidated by regeneration or destruction. */
    public function abort(): void;

    public function close(): void;
}
