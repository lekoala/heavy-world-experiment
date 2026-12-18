<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

/**
 * Logical result-transfer metrics. The byte value is a deterministic payload
 * proxy, not a claim about PostgreSQL wire encoding.
 */
final class TransferMetrics
{
    public int $statementCount = 0;
    public int $rowCount = 0;
    public int $columnValueCount = 0;
    public int $bytesProxy = 0;
    public float $driverMs = 0.0;
    public int $materializedObjectCount = 0;
    public int $jsonDocumentCount = 0;

    public function statement(): void
    {
        $this->statementCount++;
    }

    /** @param array<array-key,mixed> $row */
    public function row(array $row, int $columnCount = 0): void
    {
        $this->rowCount++;
        $width = $columnCount > 0 ? $columnCount : count($row);
        $this->columnValueCount += $width;
        $bytes = 0;
        foreach ($row as $value) {
            $bytes += self::scalarBytes($value) + 1;
        }
        $this->bytesProxy += $bytes;
    }

    public static function scalarBytes(mixed $value): int
    {
        return match (true) {
            $value === null => 1,
            is_bool($value), is_int($value) => strlen((string) $value),
            is_float($value) => strlen((string) $value),
            is_string($value) => strlen($value),
            default => strlen((string) json_encode($value)),
        };
    }

    /** @return array<string,int|float> */
    public function export(): array
    {
        return [
            'statementCount' => $this->statementCount,
            'rowCount' => $this->rowCount,
            'columnValueCount' => $this->columnValueCount,
            'bytesProxy' => $this->bytesProxy,
            'driverMs' => round($this->driverMs, 3),
            'materializedObjectCount' => $this->materializedObjectCount,
            'jsonDocumentCount' => $this->jsonDocumentCount,
        ];
    }
}
