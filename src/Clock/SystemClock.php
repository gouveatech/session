<?php

declare(strict_types=1);

namespace GouveaTech\Session\Clock;

use GouveaTech\Session\Contract\ClockInterface;
use GouveaTech\Session\Contract\MillisecondClockInterface;

final class SystemClock implements ClockInterface, MillisecondClockInterface
{
    public function now(): int
    {
        return time();
    }

    public function nowMilliseconds(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
