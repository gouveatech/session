<?php

declare(strict_types=1);

namespace GouveaTech\Session\Contract;

/** Wall-clock time in Unix milliseconds, used for lock leases and record expiry. */
interface MillisecondClockInterface
{
    public function nowMilliseconds(): int;
}
