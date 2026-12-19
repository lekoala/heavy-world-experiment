<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Pipelines;

use HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError;

final class BoundaryLocalPipeline
{
    /**
     * @param list<mixed> $records
     * @return list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}>
     */
    public static function prepare(array $records): array
    {
        $validated = [];
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                throw new GuaranteeInputError('boundary', "Record {$index} is not an object");
            }
            $validated[] = [
                'sku' => self::asNonEmptyString($record['sku'] ?? null, $index, 'sku'),
                'quantity' => self::asPositiveInteger($record['quantity'] ?? null, $index, 'quantity'),
                'unitPrice' => self::asPositiveInteger($record['unitPrice'] ?? null, $index, 'unitPrice'),
            ];
        }

        return $validated;
    }

    /**
     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}
     */
    public static function consume(array $records): array
    {
        $totalMinor = 0;
        foreach ($records as $record) {
            $totalMinor += $record['quantity'] * $record['unitPrice'];
        }

        $quantityTotal = 0;
        foreach ($records as $record) {
            $quantityTotal += $record['quantity'];
        }

        $premiumCount = 0;
        foreach ($records as $record) {
            if ($record['quantity'] >= 3) {
                $premiumCount++;
            }
        }

        $labels = [];
        foreach ($records as $record) {
            $labels[] = $record['sku'] . ':' . $record['quantity'];
        }

        return [
            'count' => count($records),
            'totalMinor' => $totalMinor,
            'quantityTotal' => $quantityTotal,
            'premiumCount' => $premiumCount,
            'labels' => $labels,
        ];
    }

    /**
     * @param list<mixed> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}
     */
    public static function process(array $records): array
    {
        return self::consume(self::prepare($records));
    }

    /** @return non-empty-string */
    private static function asNonEmptyString(mixed $value, int $index, string $field): string
    {
        if (!is_string($value) || $value === '') {
            throw new GuaranteeInputError('boundary', "Record {$index} has invalid {$field}");
        }

        return $value;
    }

    /** @return positive-int */
    private static function asPositiveInteger(mixed $value, int $index, string $field): int
    {
        if (!is_int($value) || $value < 1) {
            throw new GuaranteeInputError('boundary', "Record {$index} has invalid {$field}");
        }

        return $value;
    }

    public static function narrowingCalls(int $recordCount): int
    {
        return 3 * $recordCount;
    }
}
