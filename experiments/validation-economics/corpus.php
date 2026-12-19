<?php

declare(strict_types=1);

/**
 * Validation economics change corpus — frozen, ordered, versioned.
 *
 * Each change is a list of exact-string edits applied to the working tree.
 * An edit is `['file', 'search', 'replace']` plus an optional `occurrence`
 * (1-based) when the search string is not unique in the file. Every search
 * string must match exactly once (or at the declared occurrence) or the
 * change is invalid and the harness refuses to run it — corpus drift is a
 * protocol violation, never silently skipped.
 *
 * `verdict` is the ground-truth full-suite outcome: 'pass' for clean changes,
 * 'fail' for seeded regressions. `behaviors` names the business behaviors the
 * change affects, for diagnostic-quality analysis.
 *
 * Depths: service-logic, repository-query, fixture-adjacent, additive,
 * cosmetic.
 */
return [
    [
        'slug' => '01-clean-rename-order-total',
        'kind' => 'clean',
        'depth' => 'cosmetic',
        'verdict' => 'pass',
        'behaviors' => [],
        'description' => 'Behavior-preserving rename of the order total accumulator',
        'edits' => [
            ['file' => 'src/Domain/OrderService.php', 'search' => '$total = 0;', 'replace' => '$orderTotal = 0;'],
            ['file' => 'src/Domain/OrderService.php', 'search' => '$total += $unitPrice * $line[\'quantity\'];', 'replace' => '$orderTotal += $unitPrice * $line[\'quantity\'];'],
            ['file' => 'src/Domain/OrderService.php', 'search' => '[$total, $orderId]', 'replace' => '[$orderTotal, $orderId]'],
        ],
    ],
    [
        'slug' => '02-regress-transfer-guard',
        'kind' => 'regression',
        'depth' => 'repository-query',
        'verdict' => 'fail',
        'behaviors' => ['excessive transfer rejected', 'transfer atomicity'],
        'description' => 'Transfer no longer checks available stock at the source warehouse',
        'edits' => [
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => 'UPDATE stock_levels SET on_hand = on_hand - ? WHERE product_id = ? AND warehouse_id = ? AND on_hand - reserved >= ?',
                'replace' => 'UPDATE stock_levels SET on_hand = on_hand - ? WHERE product_id = ? AND warehouse_id = ?',
            ],
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => '[$quantity, $productId, $fromWarehouseId, $quantity],',
                'replace' => '[$quantity, $productId, $fromWarehouseId],',
            ],
        ],
    ],
    [
        'slug' => '03-clean-additive-stock-projection',
        'kind' => 'clean',
        'depth' => 'additive',
        'verdict' => 'pass',
        'behaviors' => [],
        'description' => 'Additive feature: a read-only projection of stock movements for a product',
        'edits' => [
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => '    public function available(int $productId, int $warehouseId): int',
                'replace' => '    /** @return list<array<string,mixed>> */
    public function movementsForProduct(int $productId, int $limit = 50): array
    {
        return $this->db->fetchAll(
            \'SELECT warehouse_id, quantity_delta, reason, reference, created_at FROM stock_movements WHERE product_id = ? ORDER BY id LIMIT ?\',
            [$productId, $limit],
        );
    }

    public function available(int $productId, int $warehouseId): int',
            ],
        ],
    ],
    [
        'slug' => '04-regress-release-guard',
        'kind' => 'regression',
        'depth' => 'repository-query',
        'verdict' => 'fail',
        'behaviors' => ['over-release rejected'],
        'description' => 'Release no longer checks the reserved quantity',
        'edits' => [
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => 'UPDATE stock_levels SET reserved = reserved - ? WHERE product_id = ? AND warehouse_id = ? AND reserved >= ?',
                'replace' => 'UPDATE stock_levels SET reserved = reserved - ? WHERE product_id = ? AND warehouse_id = ?',
                'occurrence' => 1,
            ],
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => 'UPDATE stock_levels SET reserved = reserved - ?
                         WHERE product_id = ? AND warehouse_id = ? AND reserved >= ?',
                'replace' => 'UPDATE stock_levels SET reserved = reserved - ?
                         WHERE product_id = ? AND warehouse_id = ?',
            ],
        ],
    ],
    [
        'slug' => '05-clean-document-transaction-naming',
        'kind' => 'clean',
        'depth' => 'cosmetic',
        'verdict' => 'pass',
        'behaviors' => [],
        'description' => 'Documentation-only change on the order placement contract',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '     * @param list<array{productId:int,warehouseId:int,quantity:int}> $lines',
                'replace' => '     * @param list<array{productId:int,warehouseId:int,quantity:int}> $lines
     *
     * The order is placed atomically: either every line is reserved and
     * persisted, or no order row is visible at all.',
            ],
        ],
    ],
    [
        'slug' => '06-regress-order-total-quantity',
        'kind' => 'regression',
        'depth' => 'service-logic',
        'verdict' => 'fail',
        'behaviors' => ['order total is unit price times quantity', 'payment stores exact total'],
        'description' => 'Order totals ignore line quantities',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '$total += $unitPrice * $line[\'quantity\'];',
                'replace' => '$total += $unitPrice;',
            ],
        ],
    ],
    [
        'slug' => '07-regress-double-payment',
        'kind' => 'regression',
        'depth' => 'service-logic',
        'verdict' => 'fail',
        'behaviors' => ['paid order cannot be paid twice'],
        'description' => 'Payment confirmation no longer requires a pending order',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '            if ($order[\'status\'] !== \'pending\') {
                throw new RuntimeException(\'Only a pending order can be paid\');
            }
',
                'replace' => '',
            ],
        ],
    ],
    [
        'slug' => '08-regress-receive-positive-check',
        'kind' => 'regression',
        'depth' => 'service-logic',
        'verdict' => 'fail',
        'behaviors' => ['zero reception rejected', 'negative reception rejected'],
        'description' => 'Stock reception no longer rejects non-positive quantities',
        'edits' => [
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => '            if ($quantity <= 0) {
                throw new RuntimeException(\'Quantity must be positive\');
            }',
                'replace' => '',
                'occurrence' => 1,
            ],
        ],
    ],
    [
        'slug' => '09-regress-seeded-price-formula',
        'kind' => 'regression',
        'depth' => 'fixture-adjacent',
        'verdict' => 'fail',
        'behaviors' => ['deterministic seeded prices', 'price mutation isolation expectation'],
        'description' => 'Seeded product prices lose their deterministic variation',
        'edits' => [
            [
                'file' => 'fixtures/WorldSeeder.php',
                'search' => '500 + (($i * 37) % 9000),',
                'replace' => '500,',
            ],
        ],
    ],
    [
        'slug' => '10-clean-extract-line-total',
        'kind' => 'clean',
        'depth' => 'service-logic',
        'verdict' => 'pass',
        'behaviors' => [],
        'description' => 'Behavior-preserving extraction of the line total multiplication',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '                $total += $unitPrice * $line[\'quantity\'];',
                'replace' => '                $total += self::lineTotal($unitPrice, $line[\'quantity\']);',
            ],
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '    /** @return array<string,mixed> */
    public function orderByReference(string $reference): array',
                'replace' => '    private static function lineTotal(int $unitPrice, int $quantity): int
    {
        return $unitPrice * $quantity;
    }

    /** @return array<string,mixed> */
    public function orderByReference(string $reference): array',
            ],
        ],
    ],
];
