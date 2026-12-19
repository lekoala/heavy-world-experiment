<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Typed;

final class SuppressingInternalVariant
{
    /**
     * Same runtime as the direct variant. The suppressions are meaningful only
     * when the upstream contract is already established; for untrusted input
     * they are a deliberately unjustified compliance mechanism.
     *
     * @mago-expect analysis:mixed-operand — the upstream internal contract is assumed to establish scalar operand types.
     * @mago-expect analysis:mixed-assignment — the upstream internal contract is assumed to establish record fields.
     * @mago-expect analysis:less-specific-nested-return-statement — the upstream internal contract is assumed to establish the result field types.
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
