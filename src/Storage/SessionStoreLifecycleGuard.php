<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionStoreInterface;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use Throwable;

/** Prevents Core scope cleanup from committing a store with pending discard intent. */
final class SessionStoreLifecycleGuard implements SessionStoreInterface
{
    private bool $discardOnly = false;
    private bool $closed = false;

    public function __construct(private readonly SessionStoreInterface $store)
    {
    }

    public function start(SessionConfiguration $configuration, ?string $requestedSessionId = null): void
    {
        $this->assertUsable();
        $this->store->start($configuration, $requestedSessionId);
    }

    public function isActive(): bool
    {
        return $this->store->isActive();
    }

    public function id(): string
    {
        $this->assertUsable();

        return $this->store->id();
    }

    public function has(string $key): bool
    {
        $this->assertUsable();

        return $this->store->has($key);
    }

    public function get(string $key): mixed
    {
        $this->assertUsable();

        return $this->store->get($key);
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertUsable();
        $this->store->set($key, $value);
    }

    public function remove(string $key): void
    {
        $this->assertUsable();
        $this->store->remove($key);
    }

    public function clear(): void
    {
        $this->assertUsable();
        $this->store->clear();
    }

    public function regenerate(): void
    {
        $this->assertUsable();
        $this->store->regenerate();
    }

    public function destroy(): void
    {
        $this->assertUsable();
        $this->store->destroy();
        $this->discardOnly = true;
    }

    public function abort(): void
    {
        if ($this->closed) {
            return;
        }

        $this->discardOnly = true;
        $this->store->abort();
        $this->closed = true;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        if ($this->discardOnly) {
            try {
                $this->store->abort();
                $this->closed = true;
            } catch (Throwable $failure) {
                throw new SessionStorageException(
                    'The session store could not be safely discarded during scope cleanup.',
                    0,
                    $failure,
                );
            }

            return;
        }

        try {
            $this->store->close();
            $this->closed = true;
        } catch (Throwable $failure) {
            $this->discardOnly = true;
            throw $failure;
        }
    }

    private function assertUsable(): void
    {
        if ($this->closed || $this->discardOnly) {
            throw new SessionStateException('The session store is no longer available for this scope.');
        }
    }
}
