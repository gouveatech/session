<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Support;

use GouveaTech\Session\Contract\ClockInterface;

final class FrozenClock implements ClockInterface
{
    public function __construct(private int $timestamp)
    {
    }

    public function now(): int
    {
        return $this->timestamp;
    }

    public function advance(int $seconds): void
    {
        $this->timestamp += $seconds;
    }
}
