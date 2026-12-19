<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Typed;

final class DirectVariant
{
    /**
     * @param list<array<array-key,mixed>> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,labels:list<string>}
     */
    public static function process(array $records): array
    {
        $totalMinor = 0;
        foreach ($records as $record) {
            $totalMinor += $record['quantity'] * $record['unitPrice'];
        }

        $quantityTotal = 0;
        foreach ($records as $record) {
            $quantityTotal += $record['quantity'];
        }

        $labels = [];
        foreach ($records as $record) {
            $labels[] = $record['sku'] . ':' . $record['quantity'];
        }

        return [
            'count' => count($records),
            'totalMinor' => $totalMinor,
            'quantityTotal' => $quantityTotal,
            'labels' => $labels,
        ];
    }
}
