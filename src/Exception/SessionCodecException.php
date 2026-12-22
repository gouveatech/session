<?php

declare(strict_types=1);

namespace GouveaTech\Session\Exception;

/** A session payload could not be encoded, or a stored payload could not be decoded and authenticated. */
final class SessionCodecException extends SessionException
{
}
