<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Pipelines;

use HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError;
use Kaly\Util\Assert;
use Throwable;

final class BoundaryAssertPipeline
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

        try {
            return [
                'sku' => Assert::stringNotEmpty($record['sku'] ?? null),
                'quantity' => Assert::positiveInteger($record['quantity'] ?? null),
                'unitPrice' => Assert::positiveInteger($record['unitPrice'] ?? null),
            ];
        } catch (Throwable $e) {
            throw new GuaranteeInputError('boundary', "Record {$index} violates its contract", 0, $e);
        }
    }

    public static function narrowingCalls(int $recordCount): int
    {
        return 3 * $recordCount;
    }
}
