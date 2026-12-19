<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Typed;

use HeavyWorld\RigorTax\Support\RigorInputError;

final class BoundaryStrictVariant
{
    /**
     * @param list<mixed> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,labels:list<string>}
     */
    public static function process(array $records): array
    {
        $validated = [];
        foreach ($records as $index => $record) {
            $validated[] = self::validateRecord($record, $index);
        }

        $totalMinor = 0;
        foreach ($validated as $record) {
            $totalMinor += $record['quantity'] * $record['unitPrice'];
        }

        $quantityTotal = 0;
        foreach ($validated as $record) {
            $quantityTotal += $record['quantity'];
        }

        $labels = [];
        foreach ($validated as $record) {
            $labels[] = $record['sku'] . ':' . $record['quantity'];
        }

        return [
            'count' => count($validated),
            'totalMinor' => $totalMinor,
            'quantityTotal' => $quantityTotal,
            'labels' => $labels,
        ];
    }

    /**
     * @return array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}
     */
    private static function validateRecord(mixed $record, int $index): array
    {
        if (!is_array($record)) {
            throw new RigorInputError('boundary', "Record {$index} is not an object");
        }

        $sku = $record['sku'] ?? null;
        if (!is_string($sku) || $sku === '') {
            throw new RigorInputError('boundary', "Record {$index} has no non-empty string sku");
        }

        $quantity = $record['quantity'] ?? null;
        if (!is_int($quantity) || $quantity < 1) {
            throw new RigorInputError('boundary', "Record {$index} has no positive integer quantity");
        }

        $unitPrice = $record['unitPrice'] ?? null;
        if (!is_int($unitPrice) || $unitPrice < 1) {
            throw new RigorInputError('boundary', "Record {$index} has no positive integer unitPrice");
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
