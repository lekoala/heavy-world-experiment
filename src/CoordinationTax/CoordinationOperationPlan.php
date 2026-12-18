<?php

declare(strict_types=1);

namespace HeavyWorld\CoordinationTax;

use RuntimeException;

/** @internal Deterministic operation plan shared by every worker in one coordination cell. */
final class CoordinationOperationPlan
{
    /**
     * @param array<array-key,mixed> $world
     * @return list<list<array{productId:int,quantity:int,warehouseId:int}>>
     */
    public static function create(array $world, string $distribution, int $operationsTotal, int $seed): array
    {
        $first = self::intWorldValue($world, 'productFirstId');
        $count = self::intWorldValue($world, 'productCount');
        $warehouseId = self::intWorldValue($world, 'warehouseId');
        if ($operationsTotal < 1) {
            throw new RuntimeException('Coordination operation plan requires at least one operation');
        }

        $plan = [];
        if ($distribution === 'pair-hot') {
            $a = $first;
            $b = $first + 1;
            for ($operation = 0; $operation < $operationsTotal; $operation++) {
                $ordered = $operation % 2 === 0 ? [$a, $b] : [$b, $a];
                $plan[] = [
                    ['productId' => $ordered[0], 'warehouseId' => $warehouseId, 'quantity' => 1],
                    ['productId' => $ordered[1], 'warehouseId' => $warehouseId, 'quantity' => 1],
                ];
            }
            return $plan;
        }

        if ($distribution === 'hot') {
            for ($operation = 0; $operation < $operationsTotal; $operation++) {
                $plan[] = self::singleLine($first, $warehouseId);
            }
            return $plan;
        }

        if ($distribution === 'uniform') {
            for ($operation = 0; $operation < $operationsTotal; $operation++) {
                $plan[] = self::singleLine($first + ($operation % $count), $warehouseId);
            }
            return $plan;
        }

        if ($distribution !== 'popular') {
            throw new RuntimeException('Unknown coordination distribution: ' . $distribution);
        }

        $popularTotal = (int) round($operationsTotal * 0.8);
        $popularTotal = max(1, min($operationsTotal, $popularTotal));
        $labels = array_merge(
            array_fill(0, $popularTotal, true),
            array_fill(0, max(0, $operationsTotal - $popularTotal), false),
        );
        if ($seed === 0) {
            throw new RuntimeException('Coordination operation plan requires a non-zero xorshift seed');
        }
        $state = $seed;
        self::shuffle($labels, $state);

        $popularProducts = [$first, $first + min(1, $count - 1)];
        $popularPool = [];
        for ($index = 0; $index < $popularTotal; $index++) {
            $popularPool[] = $popularProducts[$index % count($popularProducts)];
        }
        self::shuffle($popularPool, $state);

        $catalogueProducts = [];
        for ($offset = 2; $offset < $count; $offset++) {
            $catalogueProducts[] = $first + $offset;
        }
        if ($catalogueProducts === []) {
            $catalogueProducts = $popularProducts;
        }
        $cataloguePool = [];
        for ($index = $popularTotal; $index < $operationsTotal; $index++) {
            $cataloguePool[] = $catalogueProducts[($index - $popularTotal) % count($catalogueProducts)];
        }
        self::shuffle($cataloguePool, $state);

        $popularIndex = 0;
        $catalogueIndex = 0;
        for ($operation = 0; $operation < $operationsTotal; $operation++) {
            $productId = $labels[$operation]
                ? $popularPool[$popularIndex++]
                : $cataloguePool[$catalogueIndex++];
            $plan[] = self::singleLine($productId, $warehouseId);
        }
        return $plan;
    }

    /** @return list<array{productId:int,quantity:int,warehouseId:int}> */
    private static function singleLine(int $productId, int $warehouseId): array
    {
        return [[
            'productId' => $productId,
            'warehouseId' => $warehouseId,
            'quantity' => 1,
        ]];
    }

    /** @param array<array-key,mixed> $world */
    private static function intWorldValue(array $world, string $key): int
    {
        $value = $world[$key] ?? null;
        if (!is_int($value)) {
            throw new RuntimeException('Coordination world metadata lacks integer field: ' . $key);
        }
        return $value;
    }

    /** @param list<mixed> $values */
    private static function shuffle(array &$values, int &$state): void
    {
        for ($index = count($values) - 1; $index > 0; $index--) {
            $other = self::nextRandomInt($state) % ($index + 1);
            $temporary = $values[$index];
            $values[$index] = $values[$other];
            $values[$other] = $temporary;
        }
    }

    private static function nextRandomInt(int &$state): int
    {
        $state &= 0xffffffff;
        $state ^= ($state << 13) & 0xffffffff;
        $state ^= $state >> 17;
        $state ^= ($state << 5) & 0xffffffff;
        $state &= 0xffffffff;
        return $state;
    }
}
