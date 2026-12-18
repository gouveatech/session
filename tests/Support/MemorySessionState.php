<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Support;

final class MemorySessionState
{
    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    public bool $failReads = false;
    public bool $failAborts = false;
    public bool $failAbortAfterRollback = false;
    public bool $failDestroys = false;
    public int $closeCalls = 0;
    public int $abortCalls = 0;
    public int $openResources = 0;

    private int $sequence = 0;

    public function nextId(): string
    {
        return 'MemorySession' . str_pad((string) ++$this->sequence, 8, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed>|null */
    public function session(string $id): ?array
    {
        return $this->sessions[$id] ?? null;
    }
}
