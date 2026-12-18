<?php

declare(strict_types=1);

namespace GouveaTech\Session\Clock;

use GouveaTech\Session\Contract\ClockInterface;

final class SystemClock implements ClockInterface
{
    public function now(): int
    {
        return time();
    }
}
