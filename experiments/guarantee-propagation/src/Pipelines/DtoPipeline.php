<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Pipelines;

use HeavyWorld\GuaranteePropagation\Dto\OrderRecord;
use HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError;

final class DtoPipeline
{
    /**
     * @param list<mixed> $records
     * @return list<OrderRecord>
     */
    public static function prepare(array $records): array
    {
        $validated = [];
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                throw new GuaranteeInputError('boundary', "Record {$index} is not an object");
            }
            $validated[] = OrderRecord::fromArray($record, $index);
        }

        return $validated;
    }

    /**
     * @param list<OrderRecord> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}
     */
    public static function consume(array $records): array
    {
        $totalMinor = 0;
        foreach ($records as $record) {
            $totalMinor += $record->quantity * $record->unitPrice;
        }

        $quantityTotal = 0;
        foreach ($records as $record) {
            $quantityTotal += $record->quantity;
        }

        $premiumCount = 0;
        foreach ($records as $record) {
            if ($record->quantity >= 3) {
                $premiumCount++;
            }
        }

        $labels = [];
        foreach ($records as $record) {
            $labels[] = $record->sku . ':' . $record->quantity;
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

    public static function narrowingCalls(int $recordCount): int
    {
        return 3 * $recordCount;
    }
}
