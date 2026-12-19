<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Typed;

use HeavyWorld\RigorTax\Support\RigorInputError;

final class LocalHelpersVariant
{
    /**
     * @param list<mixed> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,labels:list<string>}
     */
    public static function process(array $records): array
    {
        $validated = [];
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                throw new RigorInputError('boundary', "Record {$index} is not an object");
            }
            $validated[] = [
                'sku' => self::asNonEmptyString($record['sku'] ?? null, $index, 'sku'),
                'quantity' => self::asPositiveInteger($record['quantity'] ?? null, $index, 'quantity'),
                'unitPrice' => self::asPositiveInteger($record['unitPrice'] ?? null, $index, 'unitPrice'),
            ];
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

    /** @return non-empty-string */
    private static function asNonEmptyString(mixed $value, int $index, string $field): string
    {
        if (!is_string($value) || $value === '') {
            throw new RigorInputError('boundary', "Record {$index} has invalid {$field}");
        }

        return $value;
    }

    /** @return positive-int */
    private static function asPositiveInteger(mixed $value, int $index, string $field): int
    {
        if (!is_int($value) || $value < 1) {
            throw new RigorInputError('boundary', "Record {$index} has invalid {$field}");
        }

        return $value;
    }

    public static function narrowingCalls(int $recordCount): int
    {
        return 3 * $recordCount;
    }
}
