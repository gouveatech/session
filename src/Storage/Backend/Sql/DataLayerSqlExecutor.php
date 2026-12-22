<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Backend\Sql;

use GouveaTech\DataLayer\Connection;

/** Runs the session statements on a gouveatech/datalayer connection (optional dependency). */
final class DataLayerSqlExecutor implements SqlExecutorInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function driver(): string
    {
        return $this->connection->driver();
    }

    public function inTransaction(): bool
    {
        return $this->connection->inTransaction();
    }

    public function execute(string $sql, array $parameters): int
    {
        return $this->connection->executeStatement($sql, $parameters);
    }

    public function fetchOne(string $sql, array $parameters): ?array
    {
        return $this->connection->fetchOne($sql, $parameters);
    }
}
