<?php

declare(strict_types=1);

namespace GouveaTech\Session\Exception;

/**
 * The store no longer owns the session: its lock was taken over after expiring, or the session was
 * destroyed or rotated by another request. Pending changes were discarded and nothing was written.
 */
final class SessionConflictException extends SessionException
{
}
