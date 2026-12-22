<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Distributed;

use GouveaTech\Session\Exception\SessionConfigurationException;

/**
 * Isolates sessions by application and, optionally, by tenant. The same session identifier presented under
 * another application or tenant maps to a different storage key, so it opens a new empty session instead.
 */
final class SessionNamespace
{
    private const PATTERN = '/\A[A-Za-z0-9._:-]{1,128}\z/D';

    public function __construct(
        public readonly string $application,
        public readonly ?string $tenant = null,
    ) {
        if (preg_match(self::PATTERN, $application) !== 1) {
            throw new SessionConfigurationException('The session application namespace is invalid.');
        }
        if ($tenant !== null && preg_match(self::PATTERN, $tenant) !== 1) {
            throw new SessionConfigurationException('The session tenant namespace is invalid.');
        }
    }

    public function withTenant(?string $tenant): self
    {
        return new self($this->application, $tenant);
    }

    /** Unambiguous, length-prefixed encoding of the namespace. */
    public function canonical(): string
    {
        $canonical = 'a' . pack('N', strlen($this->application)) . $this->application;

        return $this->tenant === null
            ? $canonical . 'n'
            : $canonical . 't' . pack('N', strlen($this->tenant)) . $this->tenant;
    }

    /** The storage key of a session identifier in this namespace; the identifier itself is never stored. */
    public function storageKey(string $sessionId): string
    {
        return hash('sha256', "gouveatech-session-v1\0" . $this->canonical() . "\0" . $sessionId);
    }

    public function equals(self $other): bool
    {
        return $this->application === $other->application && $this->tenant === $other->tenant;
    }
}
