<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Distributed;

use Closure;
use GouveaTech\Session\Storage\Backend\PdoSessionBackend;
use GouveaTech\Session\Storage\Backend\PdoSessionSchema;
use GouveaTech\Session\Storage\Backend\Sql\PdoSqlExecutor;
use GouveaTech\Session\Storage\Backend\Sql\SqlExecutorInterface;
use GouveaTech\Session\Storage\Distributed\LockStatus;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Regression: a record locked at the conditional UPDATE and released before the classifying SELECT was
 * reported as missing, so a live session was silently replaced by a new one (found by the multi-process
 * increment test: 89 of 90 updates).
 */
final class PdoLockRaceTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-session-race-' . bin2hex(random_bytes(6)) . '.sqlite';
        $pdo = $this->connect();
        foreach (PdoSessionSchema::statements('sqlite') as $statement) {
            $pdo->exec($statement);
        }
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testARecordReleasedBetweenTheTwoStatementsIsLockedNotReportedMissing(): void
    {
        $holder = new PdoSessionBackend($this->connect());
        $key = hash('sha256', 'race');
        $holderOwner = str_repeat('a', 32);
        $holder->create($key, $holderOwner, 1_000, 2_000);
        self::assertTrue($holder->write($key, $holderOwner, 0, 'live-session', 1_000, 900_000));
        self::assertSame(LockStatus::Locked, $holder->lock($key, $holderOwner, 1_100, 60_000)->status);

        $released = false;
        $contender = new PdoSessionBackend(new class (new PdoSqlExecutor($this->connect()), static function () use ($holder, $key, $holderOwner, &$released): void {
            if (!$released) {
                $released = $holder->release($key, $holderOwner);
            }
        }) implements SqlExecutorInterface {
            public function __construct(private readonly SqlExecutorInterface $inner, private readonly Closure $betweenStatements)
            {
            }

            public function driver(): string
            {
                return $this->inner->driver();
            }

            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }

            public function execute(string $sql, array $parameters): int
            {
                $affected = $this->inner->execute($sql, $parameters);
                if ($affected === 0 && str_contains($sql, 'SET lock_owner = ?, lock_expires_at = ?')) {
                    ($this->betweenStatements)();
                }

                return $affected;
            }

            public function fetchOne(string $sql, array $parameters): ?array
            {
                return $this->inner->fetchOne($sql, $parameters);
            }
        });

        $attempt = $contender->lock($key, str_repeat('b', 32), 1_200, 61_200);

        self::assertTrue($released, 'the holder released between the two statements');
        self::assertSame(LockStatus::Locked, $attempt->status);
        self::assertSame('live-session', $attempt->payload);
    }

    public function testTakeoverAfterSuccessfulUpdateIsReportedAsBusyNotMissing(): void
    {
        $holder = new PdoSessionBackend($this->connect());
        $key = hash('sha256', 'post-update-takeover-race');
        $seedOwner = str_repeat('a', 32);
        $contenderOwner = str_repeat('b', 32);
        $takeoverOwner = str_repeat('c', 32);
        $holder->create($key, $seedOwner, 1_000, 2_000);
        self::assertTrue($holder->write($key, $seedOwner, 0, 'live-session', 1_000, 900_000));

        $takenOver = false;
        $contender = new PdoSessionBackend(new class (new PdoSqlExecutor($this->connect()), static function () use (
            $holder,
            $key,
            $takeoverOwner,
            &$takenOver,
        ): void {
            $takenOver = $holder->lock($key, $takeoverOwner, 2_100, 3_100)->status === LockStatus::Locked;
        }) implements SqlExecutorInterface {
            public function __construct(private readonly SqlExecutorInterface $inner, private readonly Closure $afterUpdate)
            {
            }

            public function driver(): string
            {
                return $this->inner->driver();
            }

            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }

            public function execute(string $sql, array $parameters): int
            {
                $affected = $this->inner->execute($sql, $parameters);
                if ($affected === 1 && str_contains($sql, 'SET lock_owner = ?, lock_expires_at = ?')) {
                    ($this->afterUpdate)();
                }

                return $affected;
            }

            public function fetchOne(string $sql, array $parameters): ?array
            {
                return $this->inner->fetchOne($sql, $parameters);
            }
        });

        $attempt = $contender->lock($key, $contenderOwner, 1_100, 2_100);

        self::assertTrue($takenOver, 'the second owner takes over between update and payload read');
        self::assertSame(LockStatus::Busy, $attempt->status, 'a live record with a current owner is not missing');
    }

    private function connect(): PDO
    {
        return new PDO('sqlite:' . $this->path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
