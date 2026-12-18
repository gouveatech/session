<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Support;

final class MemorySessionState
{
    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    private int $sequence = 0;

    public function nextId(): string
    {
        return 'MemorySession' . str_pad((string) ++$this->sequence, 8, '0', STR_PAD_LEFT);
    }
}
