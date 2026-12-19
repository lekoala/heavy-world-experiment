<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Pipelines;

use HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError;

final class DefensivePipeline
{
    /**
     * @param list<mixed> $records
     * @return list<mixed>
     */
    public static function prepare(array $records): array
    {
        return $records;
    }

    /**
     * Each downstream consumer performs its own independent defensive narrowing.
     * This is a deliberate representative style, not a recommended implementation.
     *
     * @param list<mixed> $records
     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}
     */
    public static function consume(array $records): array
    {
        return [
            'count' => count($records),
            'totalMinor' => self::totalMinorConsumer($records),
            'quantityTotal' => self::quantityTotalConsumer($records),
            'premiumCount' => self::premiumCountConsumer($records),
            'labels' => self::labelsConsumer($records),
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

    /** @param list<mixed> $records */
    private static function totalMinorConsumer(array $records): int
    {
        foreach ($records as $index => $input) {
        if (!is_array($input)) {
            throw new GuaranteeInputError('consumer', "Record {$index} is not an object");
        }
        $sku = $input['sku'] ?? null;
        if (!is_string($sku) || $sku === '') {
            throw new GuaranteeInputError('consumer', "Record {$index} has no non-empty string sku");
        }
        $quantity = $input['quantity'] ?? null;
        if (!is_int($quantity) || $quantity < 1) {
            throw new GuaranteeInputError('consumer', "Record {$index} has no positive integer quantity");
        }
        $unitPrice = $input['unitPrice'] ?? null;
        if (!is_int($unitPrice) || $unitPrice < 1) {
            throw new GuaranteeInputError('consumer', "Record {$index} has no positive integer unitPrice");
        }
            $totalMinor = ($totalMinor ?? 0) + $quantity * $unitPrice;
        }

        return $totalMinor ?? 0;
    }

    /** @param list<mixed> $records */
    private static function quantityTotalConsumer(array $records): int
    {
        foreach ($records as $index => $input) {
        if (!is_array($input)) {
            throw new GuaranteeInputError('consumer', "Record {$index} is not an object");
        }
        $sku = $input['sku'] ?? null;
        if (!is_string($sku) || $sku === '') {
            throw new GuaranteeInputError('consumer', "Record {$index} has no non-empty string sku");
        }
        $quantity = $input['quantity'] ?? null;
        if (!is_int($quantity) || $quantity < 1) {
            throw new GuaranteeInputError('consumer', "Record {$index} has no positive integer quantity");
        }
        $unitPrice = $input['unitPrice'] ?? null;
        if (!is_int($unitPrice) || $unitPrice < 1) {
            throw new GuaranteeInputError('consumer', "Record {$index} has no positive integer unitPrice");
        }
            $quantityTotal = ($quantityTotal ?? 0) + $quantity;
        }

        return $quantityTotal ?? 0;
    }

    /** @param list<mixed> $records */
    private static function premiumCountConsumer(array $records): int
    {
        foreach ($records as $index => $input) {
        if (!is_array($input)) {
            throw new GuaranteeInputError('consumer', "Record {$index} is not an object");
        }
        $sku = $input['sku'] ?? null;
        if (!is_string($sku) || $sku === '') {
            throw new GuaranteeInputError('consumer', "Record {$index} has no non-empty string sku");
        }
        $quantity = $input['quantity'] ?? null;
        if (!is_int($quantity) || $quantity < 1) {
            throw new GuaranteeInputError('consumer', "Record {$index} has no positive integer quantity");
        }
        $unitPrice = $input['unitPrice'] ?? null;
        if (!is_int($unitPrice) || $unitPrice < 1) {
            throw new GuaranteeInputError('consumer', "Record {$index} has no positive integer unitPrice");
        }
            $premiumCount = ($premiumCount ?? 0) + ($quantity >= 3 ? 1 : 0);
        }

        return $premiumCount ?? 0;
    }

    /**
     * @param list<mixed> $records
     * @return list<string>
     */
    private static function labelsConsumer(array $records): array
    {
        foreach ($records as $index => $input) {
        if (!is_array($input)) {
            throw new GuaranteeInputError('consumer', "Record {$index} is not an object");
        }
        $sku = $input['sku'] ?? null;
        if (!is_string($sku) || $sku === '') {
            throw new GuaranteeInputError('consumer', "Record {$index} has no non-empty string sku");
        }
        $quantity = $input['quantity'] ?? null;
        if (!is_int($quantity) || $quantity < 1) {
            throw new GuaranteeInputError('consumer', "Record {$index} has no positive integer quantity");
        }
        $unitPrice = $input['unitPrice'] ?? null;
        if (!is_int($unitPrice) || $unitPrice < 1) {
            throw new GuaranteeInputError('consumer', "Record {$index} has no positive integer unitPrice");
        }
            $labels[] = $sku . ':' . $quantity;
        }

        return $labels ?? [];
    }


    public static function narrowingCalls(int $recordCount): int
    {
        return 12 * $recordCount;
    }
}
