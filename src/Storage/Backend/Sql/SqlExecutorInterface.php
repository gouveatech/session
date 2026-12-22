<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Backend\Sql;

/** The few SQL operations the PDO session backend needs, over PDO or a DataLayer connection. */
interface SqlExecutorInterface
{
    /** `mysql`, `pgsql` or `sqlite`. */
    public function driver(): string;

    public function inTransaction(): bool;

    /**
     * Run a parameterized write statement and return the affected-row count.
     *
     * @param list<int|string|null> $parameters
     */
    public function execute(string $sql, array $parameters): int;

    /**
     * Run a parameterized query and return its first row, or null.
     *
     * @param list<int|string|null> $parameters
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $parameters): ?array;
}
