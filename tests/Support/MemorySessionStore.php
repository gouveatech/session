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
    private ?string $originalId = null;
    /** @var array<string, mixed>|null */
    private ?array $originalData = null;
    private bool $startedWithExistingId = false;
    private bool $rotated = false;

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

        $this->startedWithExistingId = $requestedSessionId !== null
            && isset($this->state->sessions[$requestedSessionId]);
        if ($this->startedWithExistingId) {
            $this->currentId = $requestedSessionId;
        } else {
            $this->currentId = $this->state->nextId();
        }
        $this->state->sessions[$this->currentId] ??= [];
        $this->originalId = $this->currentId;
        $this->originalData = $this->state->sessions[$this->currentId];
        $this->rotated = false;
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
        $this->assertReadable();

        return array_key_exists($key, $this->sessionData());
    }

    public function get(string $key): mixed
    {
        $this->assertActive();
        $this->assertReadable();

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
        $this->rotated = true;
    }

    public function destroy(): void
    {
        $this->assertActive();
        if ($this->state->failDestroys) {
            throw new \RuntimeException('Injected memory-store destroy failure.');
        }
        unset($this->state->sessions[(string) $this->currentId]);
        $this->active = false;
        $this->currentId = null;
        $this->resetTransaction();
    }

    public function close(): void
    {
        $this->state->closeCalls++;
        $this->active = false;
        $this->currentId = null;
        $this->resetTransaction();
    }

    public function abort(): void
    {
        $this->state->abortCalls++;
        if ($this->state->failAborts) {
            throw new \RuntimeException('Injected memory-store abort failure.');
        }
        if (!$this->active || $this->currentId === null || $this->originalId === null) {
            $this->active = false;
            $this->currentId = null;
            $this->resetTransaction();

            return;
        }

        if ($this->rotated) {
            unset($this->state->sessions[$this->currentId]);
        } elseif ($this->startedWithExistingId && $this->originalData !== null) {
            $this->state->sessions[$this->originalId] = $this->originalData;
        } else {
            unset($this->state->sessions[$this->originalId]);
        }

        $this->active = false;
        $this->currentId = null;
        $this->resetTransaction();
        if ($this->state->failAbortAfterRollback) {
            throw new \RuntimeException('Injected memory-store abort failure after rollback.');
        }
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

    private function assertReadable(): void
    {
        if ($this->state->failReads) {
            throw new \RuntimeException('Injected memory-store read failure.');
        }
    }

    private function resetTransaction(): void
    {
        $this->originalId = null;
        $this->originalData = null;
        $this->startedWithExistingId = false;
        $this->rotated = false;
    }
}
