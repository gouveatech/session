<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Support;

use GouveaTech\Session\Contract\SessionBackendInterface;
use GouveaTech\Session\Storage\Distributed\LockAttempt;
use RuntimeException;

/**
 * In-memory backend for failure-path unit tests only: it can be told to throw from any operation.
 * The concurrency guarantees are proven against the real backends, never against this class.
 */
final class ScriptedBackend implements SessionBackendInterface
{
    /** @var array<string, array{payload: string, version: int, expires: int, owner: ?string, lease: int}> */
    public array $records = [];
    /** @var array<string, int> */
    public array $failures = [];
    /** @var list<string> */
    public array $calls = [];

    public function failNext(string $operation, int $times = 1): void
    {
        $this->failures[$operation] = $times;
    }

    public function lock(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): LockAttempt
    {
        $this->enter('lock');
        $record = $this->records[$key] ?? null;
        if ($record === null) {
            return LockAttempt::missing();
        }
        if ($record['owner'] !== null && $record['lease'] > $nowMilliseconds) {
            return LockAttempt::busy();
        }
        if ($record['version'] < 1 || $record['expires'] <= $nowMilliseconds) {
            return LockAttempt::missing();
        }
        $this->records[$key]['owner'] = $owner;
        $this->records[$key]['lease'] = $lockExpiresAtMilliseconds;

        return LockAttempt::locked($record['payload'], $record['version']);
    }

    public function create(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): void
    {
        $this->enter('create');
        if (isset($this->records[$key])) {
            throw new RuntimeException('duplicate');
        }
        $this->records[$key] = ['payload' => '', 'version' => 0, 'expires' => $lockExpiresAtMilliseconds, 'owner' => $owner, 'lease' => $lockExpiresAtMilliseconds];
    }

    public function renew(string $key, string $owner, int $nowMilliseconds, int $lockExpiresAtMilliseconds): bool
    {
        $this->enter('renew');
        if (($this->records[$key]['owner'] ?? null) !== $owner) {
            return false;
        }
        $this->records[$key]['lease'] = $lockExpiresAtMilliseconds;

        return true;
    }

    public function write(string $key, string $owner, int $expectedVersion, string $payload, int $nowMilliseconds, int $expiresAtMilliseconds): bool
    {
        $this->enter('write');
        $record = $this->records[$key] ?? null;
        if ($record === null || $record['owner'] !== $owner || $record['version'] !== $expectedVersion) {
            return false;
        }
        $this->records[$key] = ['payload' => $payload, 'version' => $expectedVersion + 1, 'expires' => $expiresAtMilliseconds, 'owner' => null, 'lease' => 0];

        return true;
    }

    public function release(string $key, string $owner): bool
    {
        $this->enter('release');
        if (($this->records[$key]['owner'] ?? null) !== $owner) {
            return false;
        }
        if ($this->records[$key]['version'] === 0) {
            unset($this->records[$key]);
        } else {
            $this->records[$key]['owner'] = null;
            $this->records[$key]['lease'] = 0;
        }

        return true;
    }

    public function delete(string $key): bool
    {
        $this->enter('delete');
        $existed = isset($this->records[$key]);
        unset($this->records[$key]);

        return $existed;
    }

    public function collectGarbage(int $nowMilliseconds, int $limit): int
    {
        $this->enter('collectGarbage');

        return 0;
    }

    public function lockedCount(): int
    {
        return count(array_filter($this->records, static fn (array $record): bool => $record['owner'] !== null));
    }

    private function enter(string $operation): void
    {
        $this->calls[] = $operation;
        if (($this->failures[$operation] ?? 0) > 0) {
            $this->failures[$operation]--;
            throw new RuntimeException('injected ' . $operation . ' failure with secret-dsn-detail');
        }
    }
}
