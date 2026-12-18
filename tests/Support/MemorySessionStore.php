<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Support;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionStoreInterface;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Support\SessionIdValidator;

final class MemorySessionStore implements SessionStoreInterface
{
    private bool $active = false;
    private ?string $currentId = null;

    public function __construct(private readonly MemorySessionState $state)
    {
    }

    public function start(SessionConfiguration $configuration, ?string $requestedSessionId = null): void
    {
        if ($this->active) {
            throw new SessionStateException('The memory session is already active.');
        }
        if ($requestedSessionId !== null && !SessionIdValidator::isValid($requestedSessionId)) {
            throw new SessionStateException('The requested memory session identifier is invalid.');
        }

        if ($requestedSessionId !== null && isset($this->state->sessions[$requestedSessionId])) {
            $this->currentId = $requestedSessionId;
        } else {
            $this->currentId = $this->state->nextId();
        }
        $this->state->sessions[$this->currentId] ??= [];
        $this->active = true;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function id(): string
    {
        $this->assertActive();

        return (string) $this->currentId;
    }

    public function has(string $key): bool
    {
        $this->assertActive();

        return array_key_exists($key, $this->sessionData());
    }

    public function get(string $key): mixed
    {
        $this->assertActive();

        return $this->sessionData()[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertActive();
        $this->state->sessions[(string) $this->currentId][$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->assertActive();
        unset($this->state->sessions[(string) $this->currentId][$key]);
    }

    public function clear(): void
    {
        $this->assertActive();
        $this->state->sessions[(string) $this->currentId] = [];
    }

    public function regenerate(): void
    {
        $this->assertActive();
        $oldId = (string) $this->currentId;
        $newId = $this->state->nextId();
        $this->state->sessions[$newId] = $this->state->sessions[$oldId];
        unset($this->state->sessions[$oldId]);
        $this->currentId = $newId;
    }

    public function destroy(): void
    {
        $this->assertActive();
        unset($this->state->sessions[(string) $this->currentId]);
        $this->active = false;
        $this->currentId = null;
    }

    public function close(): void
    {
        $this->active = false;
        $this->currentId = null;
    }

    /** @return array<string, mixed> */
    private function sessionData(): array
    {
        return $this->state->sessions[(string) $this->currentId];
    }

    private function assertActive(): void
    {
        if (!$this->active || $this->currentId === null) {
            throw new SessionStateException('An active memory session is required.');
        }
    }
}
