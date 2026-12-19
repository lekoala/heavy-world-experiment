<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Pipelines;

final class PhpdocPipeline
{
    /**
     * The producer-side PHPDoc contract is precise, but PHP does not enforce it.
     *
     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}> $records
     * @return list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}>
     */
    public static function prepare(array $records): array
    {
        return $records;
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
     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}
     */
    public static function process(array $records): array
    {
        return self::consume(self::prepare($records));
    }
}
