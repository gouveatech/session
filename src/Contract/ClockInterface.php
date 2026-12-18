<?php

declare(strict_types=1);

namespace GouveaTech\Session\Contract;

interface ClockInterface
{
    public function now(): int;
}
