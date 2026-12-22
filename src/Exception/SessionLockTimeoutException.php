<?php

declare(strict_types=1);

namespace GouveaTech\Session\Exception;

/** Another request kept the session lock for longer than the configured wait. */
final class SessionLockTimeoutException extends SessionException
{
}
