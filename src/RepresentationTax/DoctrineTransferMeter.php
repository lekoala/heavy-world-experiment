<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/** Driver-level result metering for Doctrine reads. */
final class DoctrineTransferMeter implements Middleware
{
    public readonly TransferMetrics $metrics;

    public function __construct()
    {
        $this->metrics = new TransferMetrics();
    }

    public function wrap(Driver $driver): Driver
    {
        return new MeteredRepresentationDriver($driver, $this->metrics);
    }

    public function reset(): void
    {
        $this->metrics->statementCount = 0;
        $this->metrics->rowCount = 0;
        $this->metrics->columnValueCount = 0;
        $this->metrics->bytesProxy = 0;
        $this->metrics->driverMs = 0.0;
        $this->metrics->materializedObjectCount = 0;
        $this->metrics->jsonDocumentCount = 0;
    }
}

final class MeteredRepresentationDriver implements Driver
{
    public function __construct(private Driver $inner, private TransferMetrics $metrics) {}

    public function connect(array $params): DriverConnection
    {
        return new MeteredRepresentationConnection($this->inner->connect($params), $this->metrics);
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

final class MeteredRepresentationConnection implements DriverConnection
{
    public function __construct(private DriverConnection $inner, private TransferMetrics $metrics) {}

    public function prepare(string $sql): Statement
    {
        return new MeteredRepresentationStatement($this->inner->prepare($sql), $this->metrics);
    }

    public function query(string $sql): Result
    {
        $this->metrics->statement();
        $started = (float) hrtime(true);
        $result = $this->inner->query($sql);
        $this->metrics->driverMs += ((float) hrtime(true) - $started) / 1e6;
        return new MeteredRepresentationResult($result, $this->metrics);
    }

    public function quote(string $value): string
    {
        return $this->inner->quote($value);
    }

    public function exec(string $sql): int|string
    {
        $this->metrics->statement();
        return $this->inner->exec($sql);
    }

    public function lastInsertId(): int|string
    {
        return $this->inner->lastInsertId();
    }

    public function beginTransaction(): void
    {
        $this->inner->beginTransaction();
    }

    public function commit(): void
    {
        $this->inner->commit();
    }

    public function rollBack(): void
    {
        $this->inner->rollBack();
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

final class MeteredRepresentationStatement implements Statement
{
    public function __construct(private Statement $inner, private TransferMetrics $metrics) {}

    public function bindValue(int|string $param, mixed $value, ParameterType $type = ParameterType::STRING): void
    {
        $this->inner->bindValue($param, $value, $type);
    }

    public function execute(): Result
    {
        $this->metrics->statement();
        $started = (float) hrtime(true);
        $result = $this->inner->execute();
        $this->metrics->driverMs += ((float) hrtime(true) - $started) / 1e6;
        return new MeteredRepresentationResult($result, $this->metrics);
    }
}

final class MeteredRepresentationResult implements Result
{
    private int $columnCount;

    public function __construct(private Result $inner, private TransferMetrics $metrics)
    {
        $this->columnCount = $inner->columnCount();
    }

    public function fetchNumeric(): array|false
    {
        $started = (float) hrtime(true);
        $row = $this->inner->fetchNumeric();
        $this->metrics->driverMs += ((float) hrtime(true) - $started) / 1e6;
        if ($row !== false) {
            $this->metrics->row($row, $this->columnCount);
        }
        return $row;
    }

    public function fetchAssociative(): array|false
    {
        $started = (float) hrtime(true);
        $row = $this->inner->fetchAssociative();
        $this->metrics->driverMs += ((float) hrtime(true) - $started) / 1e6;
        if ($row !== false) {
            $this->metrics->row($row, $this->columnCount);
        }
        return $row;
    }

    public function fetchOne(): mixed
    {
        $started = (float) hrtime(true);
        $value = $this->inner->fetchOne();
        $this->metrics->driverMs += ((float) hrtime(true) - $started) / 1e6;
        if ($value !== false) {
            $this->metrics->row([$value], 1);
        }
        return $value;
    }

    public function fetchAllNumeric(): array
    {
        $started = (float) hrtime(true);
        $rows = $this->inner->fetchAllNumeric();
        $this->metrics->driverMs += ((float) hrtime(true) - $started) / 1e6;
        foreach ($rows as $row) {
            $this->metrics->row($row, $this->columnCount);
        }
        return $rows;
    }

    public function fetchAllAssociative(): array
    {
        $started = (float) hrtime(true);
        $rows = $this->inner->fetchAllAssociative();
        $this->metrics->driverMs += ((float) hrtime(true) - $started) / 1e6;
        foreach ($rows as $row) {
            $this->metrics->row($row, $this->columnCount);
        }
        return $rows;
    }

    public function fetchFirstColumn(): array
    {
        $started = (float) hrtime(true);
        $values = $this->inner->fetchFirstColumn();
        $this->metrics->driverMs += ((float) hrtime(true) - $started) / 1e6;
        foreach ($values as $value) {
            $this->metrics->row([$value], 1);
        }
        return $values;
    }

    public function rowCount(): int|string
    {
        return $this->inner->rowCount();
    }

    public function columnCount(): int
    {
        return $this->inner->columnCount();
    }

    public function free(): void
    {
        $this->inner->free();
    }

    public function getColumnName(int $index): string
    {
        return $this->inner->getColumnName($index);
    }
}
