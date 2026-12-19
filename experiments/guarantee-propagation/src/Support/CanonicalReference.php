<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Support;

final class CanonicalReference
{
    /** @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>} */
    public static function expected(int $count): array
    {
        $totalMinor = 0;
        $quantityTotal = 0;
        $premiumCount = 0;
        $labels = [];
        foreach (Producers::seedRecords($count) as $record) {
            $totalMinor += $record['quantity'] * $record['unitPrice'];
            $quantityTotal += $record['quantity'];
            if ($record['quantity'] >= 3) {
                $premiumCount++;
            }
            $labels[] = $record['sku'] . ':' . $record['quantity'];
        }

        return [
            'count' => $count,
            'totalMinor' => $totalMinor,
            'quantityTotal' => $quantityTotal,
            'premiumCount' => $premiumCount,
            'labels' => $labels,
        ];
    }

    public static function digest(mixed $result): ?string
    {
        if (!is_array($result)) {
            return null;
        }

        return hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));
    }
}
