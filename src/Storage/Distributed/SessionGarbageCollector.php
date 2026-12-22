<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Distributed;

use GouveaTech\Session\Clock\SystemClock;
use GouveaTech\Session\Contract\MillisecondClockInterface;
use GouveaTech\Session\Contract\SessionBackendInterface;

/**
 * Removes expired session records in bounded batches. Run it from a scheduled job or a console command,
 * not from HTTP requests. Records locked by a live request are never removed.
 */
final class SessionGarbageCollector
{
    private readonly MillisecondClockInterface $clock;

    public function __construct(private readonly SessionBackendInterface $backend, ?MillisecondClockInterface $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    public function collect(int $limit = 1_000): int
    {
        return $this->backend->collectGarbage($this->clock->nowMilliseconds(), $limit);
    }
}
