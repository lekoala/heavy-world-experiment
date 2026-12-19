<?php

declare(strict_types=1);

namespace HeavyWorld\ObservationTax;

use PDO;
use PDOStatement;
use RuntimeException;

/**
 * Row iteration split by observation contract. The unobserved branch performs
 * no observer calls at all; detailed branches isolate the cost of their own
 * evidence collection.
 *
 * @internal probe-local implementation detail
 */
final class ObservedQueryIterator
{
    /**
     * @param list<int> $params
     * @return iterable<array<array-key,mixed>>
     */
    public static function rows(PDO $pdo, SqlObservationState $observation, string $fingerprint, string $sql, array $params = []): iterable
    {
        if (!$observation->detailed && $observation->strategy !== 'o2') {
            return self::unobservedRows($pdo, $sql, $params);
        }
        if ($observation->strategy === 'o2') {
            return self::lightweightRows($pdo, $observation, $sql, $params);
        }
        return self::detailedRows($pdo, $observation, $fingerprint, $sql, $params);
    }

    /**
     * @param list<int> $params
     * @return iterable<array<array-key,mixed>>
     */
    private static function unobservedRows(PDO $pdo, string $sql, array $params): iterable
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        while (($row = self::fetchRow($statement)) !== null) {
            yield $row;
        }
    }

    /**
     * @param list<int> $params
     * @return iterable<array<array-key,mixed>>
     */
    private static function lightweightRows(PDO $pdo, SqlObservationState $observation, string $sql, array $params): iterable
    {
        $observation->lightweightStatement();
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        while (($row = self::fetchRow($statement)) !== null) {
            $observation->lightweightRow($row);
            yield $row;
        }
    }

    /**
     * @param list<int> $params
     * @return iterable<array<array-key,mixed>>
     */
    private static function detailedRows(PDO $pdo, SqlObservationState $observation, string $fingerprint, string $sql, array $params): iterable
    {
        $observation->detailedStatement($fingerprint);
        $executeStarted = (float) hrtime(true);
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        $observation->detailedDriverTime($executeStarted);
        $statementRows = 0;
        $statementBytes = 0;
        while (true) {
            $fetchStarted = (float) hrtime(true);
            $row = self::fetchRow($statement);
            if ($row === null) {
                $observation->detailedDriverTime($fetchStarted);
                break;
            }
            $rowsBefore = $observation->rowCount;
            $bytesBefore = $observation->bytesProxy;
            $observation->detailedRow($fingerprint, $row, $fetchStarted);
            $statementRows += $observation->rowCount - $rowsBefore;
            $statementBytes += $observation->bytesProxy - $bytesBefore;
            yield $row;
        }
        $observation->detailedStatementEnd($fingerprint, [
            'rows' => $statementRows,
            'bytesProxy' => $statementBytes,
        ]);
    }

    /** @return array<array-key,mixed>|null */
    private static function fetchRow(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        if (!is_array($row)) {
            throw new RuntimeException('PDO returned a non-array row');
        }
        return $row;
    }
}
