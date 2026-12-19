<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Pipelines;

final class SuppressedPipeline
{
    /**
     * @param list<array<array-key,mixed>> $records
     * @return list<array<array-key,mixed>>
     */
    public static function prepare(array $records): array
    {
        return $records;
    }

    /**
     * Same runtime as the PHPDoc pipeline, but the contract is only a documented
     * upstream assumption. The expectations are meaningful only if that
     * assumption is established and owned by the producer.
     *
     * @mago-expect analysis:mixed-operand — the upstream internal contract is assumed to establish scalar operand types.
     * @mago-expect analysis:mixed-assignment — the upstream internal contract is assumed to establish record fields.
     * @mago-expect analysis:less-specific-nested-return-statement — the upstream internal contract is assumed to establish result field types.
     * @param list<array<array-key,mixed>> $records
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
     * @param list<array<array-key,mixed>> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}
     */
    public static function process(array $records): array
    {
        return self::consume(self::prepare($records));
    }
}
