<?php

declare(strict_types=1);

namespace GouveaTech\Session\Contract;

interface SessionManagerInterface
{
    public const REQUEST_ATTRIBUTE = 'gouveatech.session';

    public function start(?string $requestedSessionId = null): void;

    public function isStarted(): bool;

    public function isInvalidated(): bool;

    public function id(): string;

    public function has(string $key): bool;

    public function get(string $key, mixed $default = null): mixed;

    public function set(string $key, mixed $value): void;

    public function remove(string $key): void;

    public function regenerate(): void;

    public function invalidate(): void;

    /** Discard uncommitted changes for this request while preserving completed invalidation. */
    public function abort(): void;

    public function close(): void;
}
