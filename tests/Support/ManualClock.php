<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Support;

use GouveaTech\Session\Contract\ClockInterface;
use GouveaTech\Session\Contract\MillisecondClockInterface;

/** Deterministic clock for lock leases (milliseconds) and session metadata (seconds). */
final class ManualClock implements ClockInterface, MillisecondClockInterface
{
    public function __construct(private int $milliseconds = 1_800_000_000_000)
    {
    }

    public function now(): int
    {
        return intdiv($this->milliseconds, 1000);
    }

    public function nowMilliseconds(): int
    {
        return $this->milliseconds;
    }

    public function advance(int $milliseconds): void
    {
        $this->milliseconds += $milliseconds;
    }
}
