<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Pipelines;

use HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError;

final class BoundaryManualPipeline
{
    /**
     * @param list<mixed> $records
     * @return list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}>
     */
    public static function prepare(array $records): array
    {
        $validated = [];
        foreach ($records as $index => $record) {
            $validated[] = self::validateRecord($record, $index);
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

    /** @return array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int} */
    private static function validateRecord(mixed $record, int $index): array
    {
        if (!is_array($record)) {
            throw new GuaranteeInputError('boundary', "Record {$index} is not an object");
        }

        $sku = $record['sku'] ?? null;
        if (!is_string($sku) || $sku === '') {
            throw new GuaranteeInputError('boundary', "Record {$index} has no non-empty string sku");
        }
        $quantity = $record['quantity'] ?? null;
        if (!is_int($quantity) || $quantity < 1) {
            throw new GuaranteeInputError('boundary', "Record {$index} has no positive integer quantity");
        }
        $unitPrice = $record['unitPrice'] ?? null;
        if (!is_int($unitPrice) || $unitPrice < 1) {
            throw new GuaranteeInputError('boundary', "Record {$index} has no positive integer unitPrice");
        }

        return [
            'sku' => $sku,
            'quantity' => $quantity,
            'unitPrice' => $unitPrice,
        ];
    }

    public static function narrowingCalls(int $recordCount): int
    {
        return 3 * $recordCount;
    }
}
