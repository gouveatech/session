<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Support;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionStoreInterface;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Support\SessionIdValidator;
use RuntimeException;

/** Deliberately models a legacy store whose close() commits after abort() fails. */
final class AbortFailingSessionStore implements SessionStoreInterface
{
    private bool $active = false;
    private bool $resourceOpen = false;
    private ?string $currentId = null;

    /** @var array<string, mixed> */
    private array $workingData = [];

    public function __construct(private readonly MemorySessionState $state)
    {
    }

    public function start(SessionConfiguration $configuration, ?string $requestedSessionId = null): void
    {
        if ($this->active) {
            throw new SessionStateException('The test session store is already active.');
        }
        if ($requestedSessionId !== null && !SessionIdValidator::isValid($requestedSessionId)) {
            throw new SessionStateException('The requested test session identifier is invalid.');
        }

        $this->currentId = $requestedSessionId !== null && isset($this->state->sessions[$requestedSessionId])
            ? $requestedSessionId
            : $this->state->nextId();
        $this->workingData = $this->state->sessions[$this->currentId] ?? [];
        $this->active = true;
        $this->resourceOpen = true;
        $this->state->openResources++;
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

        return array_key_exists($key, $this->workingData);
    }

    public function get(string $key): mixed
    {
        $this->assertActive();

        return $this->workingData[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertActive();
        $this->workingData[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->assertActive();
        unset($this->workingData[$key]);
    }

    public function clear(): void
    {
        $this->assertActive();
        $this->workingData = [];
    }

    public function regenerate(): void
    {
        $this->assertActive();
        $this->currentId = $this->state->nextId();
    }

    public function destroy(): void
    {
        $this->assertActive();
        unset($this->state->sessions[(string) $this->currentId]);
        $this->releaseResource();
        $this->active = false;
        $this->workingData = [];
    }

    public function abort(): void
    {
        $this->state->abortCalls++;
        $this->releaseResource();
        $this->active = false;

        throw new RuntimeException('Injected persistent abort failure.');
    }

    public function close(): void
    {
        $this->state->closeCalls++;
        if ($this->currentId !== null) {
            $this->state->sessions[$this->currentId] = $this->workingData;
        }
        $this->releaseResource();
        $this->active = false;
        $this->workingData = [];
    }

    private function assertActive(): void
    {
        if (!$this->active || $this->currentId === null) {
            throw new SessionStateException('An active test session is required.');
        }
    }

    private function releaseResource(): void
    {
        if ($this->resourceOpen) {
            $this->state->openResources--;
            $this->resourceOpen = false;
        }
    }
}
