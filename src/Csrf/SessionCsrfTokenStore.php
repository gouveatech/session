<?php

declare(strict_types=1);

namespace GouveaTech\Session\Csrf;

use GouveaTech\Security\Crypto\Base64Url;
use GouveaTech\Security\Csrf\CsrfProtector;
use GouveaTech\Security\Csrf\CsrfTokenStoreInterface;
use GouveaTech\Security\Csrf\NativeSessionCsrfTokenStore;
use GouveaTech\Session\Contract\SessionManagerInterface;
use InvalidArgumentException;

/**
 * Keeps Security CSRF tokens in the request session through the session manager, so it works with every
 * session store (native, Redis, PDO or custom). Tokens are kept under the same attribute name and with the
 * same pruning rules as Security's native-session store, so existing native sessions stay compatible.
 */
final class SessionCsrfTokenStore implements CsrfTokenStoreInterface
{
    private readonly string $sessionKey;

    public function __construct(
        private readonly SessionManagerInterface $session,
        string $sessionKey = NativeSessionCsrfTokenStore::DEFAULT_SESSION_KEY,
    ) {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_.:-]{0,127}\z/D', $sessionKey) !== 1
            || str_starts_with($sessionKey, '__gouveatech_')
        ) {
            throw new InvalidArgumentException('The CSRF session key is invalid.');
        }
        $this->sessionKey = $sessionKey;
    }

    /** @return array<string, int> */
    public function all(): array
    {
        $this->startSession();
        $stored = $this->session->get($this->sessionKey);
        if (!is_array($stored)) {
            return [];
        }

        $tokens = [];
        foreach ($stored as $token => $expiresAt) {
            if (is_string($token) && self::isValidToken($token) && is_int($expiresAt)) {
                $tokens[$token] = $expiresAt;
            }
        }

        return $tokens;
    }

    public function add(string $token, int $expiresAt, int $now, int $maximum): void
    {
        if (!self::isValidToken($token) || $expiresAt <= $now || $maximum < 1 || $maximum > CsrfProtector::MAX_TOKENS) {
            throw new InvalidArgumentException('The CSRF token storage request is invalid.');
        }

        $tokens = [];
        foreach ($this->all() as $existing => $existingExpiry) {
            if ($existingExpiry > $now) {
                $tokens[$existing] = $existingExpiry;
            }
        }
        asort($tokens, SORT_NUMERIC);
        while (count($tokens) >= $maximum) {
            unset($tokens[array_key_first($tokens)]);
        }
        $tokens[$token] = $expiresAt;
        $this->session->set($this->sessionKey, $tokens);
    }

    public function clear(): void
    {
        $this->startSession();
        $this->session->remove($this->sessionKey);
    }

    private function startSession(): void
    {
        if (!$this->session->isStarted()) {
            $this->session->start();
        }
    }

    private static function isValidToken(string $token): bool
    {
        if (strlen($token) !== 43) {
            return false;
        }
        try {
            return strlen(Base64Url::decode($token)) === 32;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
