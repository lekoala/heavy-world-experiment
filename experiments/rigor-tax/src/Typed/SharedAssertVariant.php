<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Typed;

use HeavyWorld\RigorTax\Support\RigorInputError;
use Kaly\Util\Assert;
use Throwable;

final class SharedAssertVariant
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
        try {
            if (!is_array($record)) {
                throw new RigorInputError('boundary', "Record {$index} is not an object");
            }

            return [
                'sku' => Assert::stringNotEmpty($record['sku'] ?? null),
                'quantity' => Assert::positiveInteger($record['quantity'] ?? null),
                'unitPrice' => Assert::positiveInteger($record['unitPrice'] ?? null),
            ];
        } catch (RigorInputError $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RigorInputError('boundary', "Record {$index} violates the input contract", 0, $e);
        }
    }

    public static function narrowingCalls(int $recordCount): int
    {
        return 3 * $recordCount;
    }
}
