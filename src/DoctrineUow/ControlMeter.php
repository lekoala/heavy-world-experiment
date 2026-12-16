<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * Driver-level transaction-control and statement metering for the Doctrine
 * experiment. Counts what actually reaches the driver, which is how DBAL
 * savepoint nesting becomes visible.
 */
final class ControlMeter implements Middleware
{
    /** @var array<string,int> */
    public private(set) array $categories = [];
    /** @var array<string,float> */
    public private(set) array $categoryMs = [];
    public private(set) int $statementCount = 0;
    private float $transactionStartedAt = 0.0;
    public private(set) float $explicitTransactionMs = 0.0;
    public private(set) int $explicitTransactionCount = 0;

    public function wrap(Driver $driver): Driver
    {
        return new MeteredDriver($driver, $this);
    }

    public function hit(string $category, float $startedAt): void
    {
        $durationMs = ((float) hrtime(true) - $startedAt) / 1e6;
        $this->categories[$category] = ($this->categories[$category] ?? 0) + 1;
        $this->categoryMs[$category] = ($this->categoryMs[$category] ?? 0.0) + $durationMs;
        if ($category === 'BEGIN') {
            $this->transactionStartedAt = (float) hrtime(true);
        }
        if (($category === 'COMMIT' || $category === 'ROLLBACK') && $this->transactionStartedAt > 0.0) {
            $this->explicitTransactionMs += ((float) hrtime(true) - $this->transactionStartedAt) / 1e6;
            $this->explicitTransactionCount++;
            $this->transactionStartedAt = 0.0;
        }
    }

    public function scanSql(string $sql): void
    {
        $normalized = strtoupper((string) preg_replace('/\s+/', ' ', trim($sql)));
        $category = match (true) {
            str_starts_with($normalized, 'SAVEPOINT') => 'SAVEPOINT',
            str_starts_with($normalized, 'RELEASE SAVEPOINT') => 'RELEASE SAVEPOINT',
            str_starts_with($normalized, 'ROLLBACK TO SAVEPOINT') => 'ROLLBACK TO SAVEPOINT',
            default => null,
        };
        if ($category !== null) {
            $this->hit($category, (float) hrtime(true));
        }
    }

    public function statement(): void
    {
        $this->statementCount++;
    }

    public function reset(): void
    {
        $this->categories = [];
        $this->categoryMs = [];
        $this->statementCount = 0;
        $this->explicitTransactionMs = 0.0;
        $this->explicitTransactionCount = 0;
        $this->transactionStartedAt = 0.0;
    }

    /** @return array<string,mixed> */
    public function export(): array
    {
        return [
            'categories' => $this->categories,
            'categoryMs' => array_map(static fn (float $v): float => round($v, 3), $this->categoryMs),
            'controlCount' => array_sum($this->categories),
            'controlMs' => round(array_sum($this->categoryMs), 3),
            'statementCount' => $this->statementCount,
            'explicitTransactionCount' => $this->explicitTransactionCount,
            'explicitTransactionMs' => round($this->explicitTransactionMs, 3),
        ];
    }
}

final class MeteredStatement implements Statement
{
    public function __construct(private Statement $inner, private ControlMeter $meter) {}

    public function bindValue(int|string $param, mixed $value, \Doctrine\DBAL\ParameterType $type = \Doctrine\DBAL\ParameterType::STRING): void
    {
        $this->inner->bindValue($param, $value, $type);
    }

    public function execute(): Result
    {
        $this->meter->statement();
        return $this->inner->execute();
    }
}

final class MeteredConnection implements DriverConnection
{
    public function __construct(private DriverConnection $inner, private ControlMeter $meter) {}

    public function prepare(string $sql): Statement
    {
        $this->meter->scanSql($sql);
        return new MeteredStatement($this->inner->prepare($sql), $this->meter);
    }

    public function query(string $sql): Result
    {
        $this->meter->scanSql($sql);
        $this->meter->statement();
        return $this->inner->query($sql);
    }

    public function quote(string $value): string
    {
        return $this->inner->quote($value);
    }

    public function exec(string $sql): int|string
    {
        $this->meter->scanSql($sql);
        $this->meter->statement();
        return $this->inner->exec($sql);
    }

    public function lastInsertId(): int|string
    {
        return $this->inner->lastInsertId();
    }

    public function beginTransaction(): void
    {
        $started = (float) hrtime(true);
        $this->inner->beginTransaction();
        $this->meter->hit('BEGIN', $started);
    }

    public function commit(): void
    {
        $started = (float) hrtime(true);
        $this->inner->commit();
        $this->meter->hit('COMMIT', $started);
    }

    public function rollBack(): void
    {
        $started = (float) hrtime(true);
        $this->inner->rollBack();
        $this->meter->hit('ROLLBACK', $started);
    }

    public function getNativeConnection()
    {
        return $this->inner->getNativeConnection();
    }

    public function getServerVersion(): string
    {
        return $this->inner->getServerVersion();
    }
}

final class MeteredDriver implements Driver
{
    public function __construct(private Driver $inner, private ControlMeter $meter) {}

    public function connect(array $params): DriverConnection
    {
        return new MeteredConnection($this->inner->connect($params), $this->meter);
    }

    public function getDatabasePlatform(\Doctrine\DBAL\ServerVersionProvider $versionProvider): \Doctrine\DBAL\Platforms\AbstractPlatform
    {
        return $this->inner->getDatabasePlatform($versionProvider);
    }

    public function getExceptionConverter(): Driver\API\ExceptionConverter
    {
        return $this->inner->getExceptionConverter();
    }
}
