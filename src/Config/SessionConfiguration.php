<?php

declare(strict_types=1);

namespace GouveaTech\Session\Config;

use GouveaTech\Security\Http\CookieOptions;
use GouveaTech\Session\Exception\SessionConfigurationException;

final class SessionConfiguration
{
    private readonly CookieOptions $cookieOptions;

    public function __construct(
        public readonly string $name = 'GOUVEATECHSESSID',
        public readonly bool $secure = true,
        public readonly bool $httpOnly = true,
        public readonly string $sameSite = 'Lax',
        public readonly string $cookiePath = '/',
        public readonly ?string $cookieDomain = null,
        public readonly int $idleTimeoutSeconds = 1800,
        public readonly int $absoluteLifetimeSeconds = 43200,
    ) {
        $hostPrefix = str_starts_with($name, '__Host-');
        $securePrefix = str_starts_with($name, '__Secure-');
        $validName = preg_match('/\A[A-Za-z][A-Za-z0-9]{0,63}\z/D', $name) === 1
            || preg_match('/\A__(?:Host|Secure)-[A-Za-z][A-Za-z0-9]{0,63}\z/D', $name) === 1;
        if (!$validName) {
            throw new SessionConfigurationException('The session cookie name is invalid.');
        }

        if (($hostPrefix && (!$secure || $cookiePath !== '/' || $cookieDomain !== null))
            || (($hostPrefix || $securePrefix) && !$secure)
        ) {
            throw new SessionConfigurationException('The session cookie prefix requirements are not satisfied.');
        }

        if ($idleTimeoutSeconds < 1
            || $absoluteLifetimeSeconds < 1
            || $idleTimeoutSeconds > $absoluteLifetimeSeconds
            || $absoluteLifetimeSeconds > 31536000
        ) {
            throw new SessionConfigurationException('The session expiration settings are invalid.');
        }

        try {
            $this->cookieOptions = new CookieOptions(
                path: $cookiePath,
                domain: $cookieDomain,
                secure: $secure,
                httpOnly: $httpOnly,
                sameSite: $sameSite,
            );
        } catch (\Throwable) {
            throw new SessionConfigurationException('The session cookie settings are invalid.');
        }
    }

    public function cookieOptions(): CookieOptions
    {
        return $this->cookieOptions;
    }
}
