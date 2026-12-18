<?php

declare(strict_types=1);

namespace GouveaTech\Session\Support;

final class SessionIdValidator
{
    public static function isValid(string $sessionId): bool
    {
        return preg_match('/\A[A-Za-z0-9,-]{1,256}\z/D', $sessionId) === 1;
    }

    public static function fromCookieValue(string $cookieValue): ?string
    {
        if (self::isValid($cookieValue)) {
            return $cookieValue;
        }

        $decoded = rawurldecode($cookieValue);
        if (self::isValid($decoded) && rawurlencode($decoded) === $cookieValue) {
            return $decoded;
        }

        return null;
    }
}
