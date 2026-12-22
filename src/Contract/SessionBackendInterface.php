<?php

declare(strict_types=1);

namespace GouveaTech\Session\Contract;

use GouveaTech\Session\Storage\Distributed\LockAttempt;

/**
 * Record storage for the distributed session store. A record holds one encoded payload, a version, an
 * expiry, and an optional lock (owner + lease expiry), all under one opaque 64-character key.
 *
 * Every method must be atomic on its own: the lock and the data live in the same record, so a write is
 * accepted only while the caller owns an unexpired lease and the version it read is current. This is the
 * fencing that prevents an expired, superseded request from overwriting a newer session.
 *
 * Times are Unix milliseconds supplied by the caller. Backends must not fall back to another storage,
 * and must report infrastructure failures by throwing.
 */
interface SessionBackendInterface
{
    /** Lock a live record (version >= 1, not expired) whose lock is free or whose lease has expired. */
    public function lock(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): LockAttempt;

    /**
     * Create a new, empty record (version 0) already locked by the owner. The record expires with its lock
     * until the first write. Fails by throwing when the key already exists.
     */
    public function create(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): void;

    /** Extend a still-valid lease. False when it expired or the caller no longer owns the lock. */
    public function renew(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): bool;

    /**
     * Store the payload, increment the version and release the lock, only while the caller owns an unexpired
     * lease and the stored version equals the expected version. False when either condition no longer holds.
     */
    public function write(
        string $key,
        string $owner,
        int $expectedVersion,
        string $payload,
        int $nowMilliseconds,
        int $expiresAtMilliseconds,
    ): bool;

    /** Release the caller's lock without writing; an unwritten (version 0) record is removed. */
    public function release(string $key, string $owner): bool;

    /** Remove the record regardless of who holds its lock: destruction and rotation are authoritative. */
    public function delete(string $key): bool;

    /** Remove expired, unlocked records (and records whose lock lease also expired). Returns how many. */
    public function collectGarbage(int $nowMilliseconds, int $limit): int;
}
