<?php

declare(strict_types=1);

namespace GouveaTech\Session\Csrf;

use GouveaTech\Security\Csrf\CsrfTokenStoreInterface;
use GouveaTech\Security\Csrf\NativeSessionCsrfTokenStore;
use GouveaTech\Session\Contract\SessionManagerInterface;

/** Activates the request session before delegating CSRF storage to Security. */
final class SessionCsrfTokenStore implements CsrfTokenStoreInterface
{
    private readonly NativeSessionCsrfTokenStore $store;

    public function __construct(
        private readonly SessionManagerInterface $session,
        string $sessionKey = NativeSessionCsrfTokenStore::DEFAULT_SESSION_KEY,
    ) {
        $this->store = new NativeSessionCsrfTokenStore($sessionKey);
    }

    /** @return array<string, int> */
    public function all(): array
    {
        $this->startSession();

        return $this->store->all();
    }

    public function add(string $token, int $expiresAt, int $now, int $maximum): void
    {
        $this->startSession();
        $this->store->add($token, $expiresAt, $now, $maximum);
    }

    public function clear(): void
    {
        $this->startSession();
        $this->store->clear();
    }

    private function startSession(): void
    {
        if (!$this->session->isStarted()) {
            $this->session->start();
        }
    }
}
