<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Typed;

use HeavyWorld\RigorTax\Support\RigorInputError;

final class DefensiveEverywhereVariant
{
    /**
     * @param list<mixed> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,labels:list<string>}
     */
    public static function process(array $records): array
    {
        $totalMinor = 0;
        foreach ($records as $index => $input) {
            $record = self::requireValidRecord($input, $index);
            $totalMinor += $record['quantity'] * $record['unitPrice'];
        }

        $quantityTotal = 0;
        foreach ($records as $index => $input) {
            $record = self::requireValidRecord($input, $index);
            $quantityTotal += $record['quantity'];
        }

        $labels = [];
        foreach ($records as $index => $input) {
            $record = self::requireValidRecord($input, $index);
            $labels[] = $record['sku'] . ':' . $record['quantity'];
        }

        return [
            'count' => count($records),
            'totalMinor' => $totalMinor,
            'quantityTotal' => $quantityTotal,
            'labels' => $labels,
        ];
    }

    /**
     * @return array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}
     */
    private static function requireValidRecord(mixed $input, int $index): array
    {
        if (!is_array($input)) {
            throw new RigorInputError('consumer', "Record {$index} is not an object");
        }

        $sku = $input['sku'] ?? null;
        if (!is_string($sku) || $sku === '') {
            throw new RigorInputError('consumer', "Record {$index} has no non-empty string sku");
        }

        $quantity = $input['quantity'] ?? null;
        if (!is_int($quantity) || $quantity < 1) {
            throw new RigorInputError('consumer', "Record {$index} has no positive integer quantity");
        }

        $unitPrice = $input['unitPrice'] ?? null;
        if (!is_int($unitPrice) || $unitPrice < 1) {
            throw new RigorInputError('consumer', "Record {$index} has no positive integer unitPrice");
        }

        return [
            'sku' => $sku,
            'quantity' => $quantity,
            'unitPrice' => $unitPrice,
        ];
    }

    public static function narrowingCalls(int $recordCount): int
    {
        return 9 * $recordCount;
    }
}
