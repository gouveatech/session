<?php

declare(strict_types=1);

namespace GouveaTech\Session\Http;

use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Exception\SessionStateException;

/** Defers storage access until a handler actually uses the request session. */
final class LazySessionManager implements SessionManagerInterface
{
    private bool $startedOnce = false;
    private bool $closeRequested = false;
    private bool $finished = false;
    private bool $invalidated = false;
    private ?string $lastKnownId = null;

    public function __construct(
        private readonly SessionManagerInterface $manager,
        private readonly ?string $requestedSessionId,
    ) {
    }

    public function start(?string $requestedSessionId = null): void
    {
        $this->assertOpen();
        if (!$this->manager->isStarted()) {
            $this->manager->start($requestedSessionId ?? $this->requestedSessionId);
        }
        $this->rememberStartedSession();
    }

    public function isStarted(): bool
    {
        return !$this->closeRequested && $this->manager->isStarted();
    }

    public function isInvalidated(): bool
    {
        return $this->invalidated || $this->manager->isInvalidated();
    }

    public function id(): string
    {
        $this->ensureStarted();
        $this->lastKnownId = $this->manager->id();

        return $this->lastKnownId;
    }

    public function has(string $key): bool
    {
        $this->ensureStarted();

        return $this->manager->has($key);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->ensureStarted();

        return $this->manager->get($key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        $this->ensureStarted();
        $this->manager->set($key, $value);
    }

    public function remove(string $key): void
    {
        $this->ensureStarted();
        $this->manager->remove($key);
    }

    public function regenerate(): void
    {
        $this->ensureStarted();
        $this->manager->regenerate();
        $this->lastKnownId = $this->manager->id();
    }

    public function invalidate(): void
    {
        $this->ensureStarted();
        $this->invalidated = true;
        $this->lastKnownId = null;
        $this->manager->invalidate();
    }

    /** Request closure without committing before the middleware knows handler execution succeeded. */
    public function close(): void
    {
        if ($this->finished || $this->closeRequested) {
            return;
        }
        if ($this->manager->isStarted() && !$this->isInvalidated()) {
            $this->lastKnownId = $this->manager->id();
            $this->startedOnce = true;
        }

        $this->closeRequested = true;
    }

    public function abort(): void
    {
        if ($this->finished) {
            return;
        }

        try {
            if (!$this->isInvalidated()) {
                $this->manager->abort();
            }
        } finally {
            $this->closeRequested = true;
            $this->finished = true;
            $this->lastKnownId = null;
        }
    }

    /** Finalize the wrapped manager after the middleware has prepared its response. */
    public function finishRequest(): void
    {
        if ($this->finished) {
            return;
        }

        try {
            if ($this->manager->isStarted() && !$this->isInvalidated()) {
                $this->lastKnownId = $this->manager->id();
                $this->startedOnce = true;
            }
            $this->manager->close();
        } finally {
            $this->closeRequested = true;
            $this->finished = true;
        }
    }

    public function wasStarted(): bool
    {
        return $this->startedOnce;
    }

    public function responseIdentifier(): ?string
    {
        if ($this->isInvalidated() || !$this->startedOnce) {
            return null;
        }
        if ($this->manager->isStarted()) {
            $this->lastKnownId = $this->manager->id();
        }

        return $this->lastKnownId;
    }

    private function ensureStarted(): void
    {
        $this->assertOpen();
        if (!$this->manager->isStarted()) {
            $this->start($this->requestedSessionId);
        }
        if (!$this->manager->isStarted()) {
            throw new SessionStateException('The request session could not be opened.');
        }
    }

    private function rememberStartedSession(): void
    {
        if ($this->manager->isStarted()) {
            $this->startedOnce = true;
            $this->lastKnownId = $this->manager->id();
        }
    }

    private function assertOpen(): void
    {
        if ($this->closeRequested || $this->finished || $this->isInvalidated()) {
            throw new SessionStateException('The request session is no longer available.');
        }
    }
}
