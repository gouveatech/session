<?php

declare(strict_types=1);

namespace GouveaTech\Session\Exception;

use Throwable;

final class SessionStorageException extends SessionException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?Throwable $additionalCause = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** Return a second failure retained when one operation fails while handling another. */
    public function getAdditionalCause(): ?Throwable
    {
        return $this->additionalCause;
    }
}
