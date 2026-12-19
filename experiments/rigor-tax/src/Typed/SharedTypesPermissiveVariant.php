<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Typed;

use Kaly\Util\Types;

final class SharedTypesPermissiveVariant
{
    /**
     * @param list<mixed> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,labels:list<string>}
     */
    public static function process(array $records): array
    {
        $validated = [];
        foreach ($records as $record) {
            $validated[] = self::narrowRecord($record);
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
     * Types narrows without conversion and never throws. The fallback is a
     * deliberate permissive input contract, not a validation failure.
     *
     * @return array{sku:string,quantity:int,unitPrice:int}
     */
    private static function narrowRecord(mixed $record): array
    {
        if (!is_array($record)) {
            $record = [];
        }

        return [
            'sku' => Types::nonEmptyStringOrNull($record['sku'] ?? null) ?? 'unknown',
            'quantity' => Types::intOrNull($record['quantity'] ?? null) ?? 0,
            'unitPrice' => Types::intOrNull($record['unitPrice'] ?? null) ?? 0,
        ];
    }

    public static function narrowingCalls(int $recordCount): int
    {
        return 3 * $recordCount;
    }
}
