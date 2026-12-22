<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Distributed;

enum LockStatus: string
{
    /** The record exists, has not expired, and is now locked by the caller. */
    case Locked = 'locked';
    /** Another owner holds an unexpired lease on the record. */
    case Busy = 'busy';
    /** No live record exists under the key: it never existed, expired, or was destroyed. */
    case Missing = 'missing';
}
