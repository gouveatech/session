<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Backend\Sql;

use GouveaTech\Session\Exception\SessionStorageException;
use PDO;
use PDOStatement;

/**
 * Runs the session statements on a PDO connection without changing its attributes. Works in any error
 * mode: a statement that reports failure through its return value is turned into an exception.
 */
final class PdoSqlExecutor implements SqlExecutorInterface
{
    private readonly string $driver;

    public function __construct(private readonly PDO $pdo)
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!is_string($driver)) {
            throw new SessionStorageException('The PDO driver name is unavailable.');
        }
        $this->driver = $driver;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    public function execute(string $sql, array $parameters): int
    {
        return $this->run($sql, $parameters)->rowCount();
    }

    public function fetchOne(string $sql, array $parameters): ?array
    {
        $statement = $this->run($sql, $parameters);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if ($row === false) {
            return null;
        }

        $normalized = [];
        foreach ($row as $column => $value) {
            $normalized[(string) $column] = $value;
        }

        return $normalized;
    }

    /** @param list<int|string|null> $parameters */
    private function run(string $sql, array $parameters): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if (!$statement instanceof PDOStatement) {
            throw new SessionStorageException('The session statement could not be prepared.');
        }
        foreach ($parameters as $index => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue($index + 1, $value, $type);
        }
        if ($statement->execute() === false) {
            throw new SessionStorageException('The session statement failed.');
        }

        return $statement;
    }
}
