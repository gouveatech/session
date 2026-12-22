<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Distributed;

use GouveaTech\Session\Exception\SessionStorageException;

/** Result of one lock attempt; carries the stored payload and version when the lock was granted. */
final class LockAttempt
{
    private function __construct(
        public readonly LockStatus $status,
        public readonly ?string $payload,
        public readonly int $version,
    ) {
    }

    public static function locked(string $payload, int $version): self
    {
        if ($version < 1) {
            throw new SessionStorageException('A locked session record must have a positive version.');
        }

        return new self(LockStatus::Locked, $payload, $version);
    }

    public static function busy(): self
    {
        return new self(LockStatus::Busy, null, 0);
    }

    public static function missing(): self
    {
        return new self(LockStatus::Missing, null, 0);
    }
}
