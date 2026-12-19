<?php

declare(strict_types=1);

/**
 * Validation economics change corpus v2 — cumulative commit sequence.
 *
 * The corpus models a development session as an ordered sequence of commits.
 * Unlike v1 (independent mutations on a pristine tree), changes are
 * CUMULATIVE: each commit builds on the tree state left by the previous
 * ones. Seeded regressions are introduced by some commits and fixed by
 * later ones — measuring when evidence appears inside the editing loop,
 * and whether a regression is still undetected when the integration
 * checkpoint arrives.
 *
 * Commit kinds:
 * - clean: behavior-preserving or additive change; negative control
 * - regression: introduces a seeded defect; `introduces` names the defect id
 * - fix: removes a seeded defect introduced earlier; `fixes` names it
 *
 * Ground truth is NOT declared here beyond intent. The qualification tool
 * measures the full-suite verdicts of both families (phpunit, kaly) at
 * every cumulative commit on an isolated worktree and records them in
 * qualification.json. A defect is only part of the experiment when its
 * introducing commit fails at least one family's full suite and its fixing
 * commit restores a pass. Measurement never trusts intent.
 *
 * Edit semantics: exact-string replacement, cumulative per file in commit
 * order. `occurrence` (1-based) disambiguates non-unique search strings.
 * A mismatch is corpus drift and aborts everything — never skipped.
 *
 * Depths: service-logic, repository-query, transaction-boundary,
 * cross-service, fixture-adjacent, additive, cosmetic.
 */
return [
    [
        'commit' => 'c01',
        'kind' => 'clean',
        'depth' => 'cosmetic',
        'intent' => 'Rename the order total accumulator for clarity',
        'edits' => [
            ['file' => 'src/Domain/OrderService.php', 'search' => '$total = 0;', 'replace' => '$orderTotal = 0;'],
            ['file' => 'src/Domain/OrderService.php', 'search' => '$total += $unitPrice * $line[\'quantity\'];', 'replace' => '$orderTotal += $unitPrice * $line[\'quantity\'];'],
            ['file' => 'src/Domain/OrderService.php', 'search' => '[$total, $orderId]', 'replace' => '[$orderTotal, $orderId]'],
        ],
    ],
    [
        'commit' => 'c02',
        'kind' => 'regression',
        'introduces' => 'transfer-guard',
        'depth' => 'repository-query',
        'intent' => 'Transfer no longer checks available stock at the source warehouse',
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
        'commit' => 'c03',
        'kind' => 'clean',
        'depth' => 'additive',
        'intent' => 'Add a read-only projection of stock movements for a product',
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
        'commit' => 'c04',
        'kind' => 'fix',
        'fixes' => 'transfer-guard',
        'depth' => 'repository-query',
        'intent' => 'Restore the available-stock guard on transfers',
        'edits' => [
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => 'UPDATE stock_levels SET on_hand = on_hand - ? WHERE product_id = ? AND warehouse_id = ?',
                'replace' => 'UPDATE stock_levels SET on_hand = on_hand - ? WHERE product_id = ? AND warehouse_id = ? AND on_hand - reserved >= ?',
            ],
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => '[$quantity, $productId, $fromWarehouseId],',
                'replace' => '[$quantity, $productId, $fromWarehouseId, $quantity],',
            ],
        ],
    ],
    [
        'commit' => 'c05',
        'kind' => 'regression',
        'introduces' => 'order-total-quantity',
        'depth' => 'service-logic',
        'intent' => 'Order totals ignore line quantities (applied to the renamed accumulator)',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '$orderTotal += $unitPrice * $line[\'quantity\'];',
                'replace' => '$orderTotal += $unitPrice;',
            ],
        ],
    ],
    [
        'commit' => 'c06',
        'kind' => 'regression',
        'introduces' => 'cancel-no-release',
        'depth' => 'cross-service',
        'intent' => 'Cancellation no longer releases reserved stock (cross-service effect: inventory tests never exercise cancellation)',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '            foreach ($lines as $index => $line) {
                $this->inventory->releaseStock(
                    (int) $line[\'product_id\'],
                    (int) $line[\'warehouse_id\'],
                    (int) $line[\'quantity\'],
                    $order[\'reference\'] . \':\' . $index . \':cancel\',
                );
            }
',
                'replace' => '',
            ],
        ],
    ],
    [
        'commit' => 'c07',
        'kind' => 'clean',
        'depth' => 'cosmetic',
        'intent' => 'Document the atomicity contract of order placement',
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
        'commit' => 'c08',
        'kind' => 'fix',
        'fixes' => 'order-total-quantity',
        'depth' => 'service-logic',
        'intent' => 'Restore quantity-aware order totals',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '$orderTotal += $unitPrice;',
                'replace' => '$orderTotal += $unitPrice * $line[\'quantity\'];',
            ],
        ],
    ],
    [
        'commit' => 'c09',
        'kind' => 'regression',
        'introduces' => 'double-payment',
        'depth' => 'transaction-boundary',
        'intent' => 'Payment confirmation no longer requires a pending order',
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
        'commit' => 'c10',
        'kind' => 'regression',
        'introduces' => 'seeded-price-formula',
        'depth' => 'fixture-adjacent',
        'intent' => 'Seeded product prices lose their deterministic variation',
        'edits' => [
            [
                'file' => 'fixtures/WorldSeeder.php',
                'search' => '500 + (($i * 37) % 9000),',
                'replace' => '500,',
            ],
        ],
    ],
    [
        'commit' => 'c11',
        'kind' => 'fix',
        'fixes' => 'double-payment',
        'depth' => 'transaction-boundary',
        'intent' => 'Restore the pending-status precondition on payment confirmation',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '            $this->db->execute(
                \'INSERT INTO payments (order_id, amount_minor, status, created_at) VALUES (?, ?, ?, ?)\',',
                'replace' => '            if ($order[\'status\'] !== \'pending\') {
                throw new RuntimeException(\'Only a pending order can be paid\');
            }
            $this->db->execute(
                \'INSERT INTO payments (order_id, amount_minor, status, created_at) VALUES (?, ?, ?, ?)\',',
            ],
        ],
    ],
    [
        'commit' => 'c12',
        'kind' => 'regression',
        'introduces' => 'release-over-reserved',
        'depth' => 'repository-query',
        'intent' => 'Release no longer checks the reserved quantity',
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
        'commit' => 'c13',
        'kind' => 'clean',
        'depth' => 'service-logic',
        'intent' => 'Extract the line total multiplication (behavior-preserving)',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '                $orderTotal += $unitPrice * $line[\'quantity\'];',
                'replace' => '                $orderTotal += self::lineTotal($unitPrice, $line[\'quantity\']);',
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
    [
        'commit' => 'c14',
        'kind' => 'fix',
        'fixes' => 'release-over-reserved',
        'depth' => 'repository-query',
        'intent' => 'Restore the reserved-quantity guard on release',
        'edits' => [
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => 'UPDATE stock_levels SET reserved = reserved - ? WHERE product_id = ? AND warehouse_id = ?',
                'replace' => 'UPDATE stock_levels SET reserved = reserved - ? WHERE product_id = ? AND warehouse_id = ? AND reserved >= ?',
                'occurrence' => 1,
            ],
            [
                'file' => 'src/Domain/Inventory.php',
                'search' => 'UPDATE stock_levels SET reserved = reserved - ?
                         WHERE product_id = ? AND warehouse_id = ?',
                'replace' => 'UPDATE stock_levels SET reserved = reserved - ?
                         WHERE product_id = ? AND warehouse_id = ? AND reserved >= ?',
            ],
        ],
    ],
    [
        'commit' => 'c15',
        'kind' => 'fix',
        'fixes' => 'cancel-no-release',
        'depth' => 'cross-service',
        'intent' => 'Restore stock release on cancellation',
        'edits' => [
            [
                'file' => 'src/Domain/OrderService.php',
                'search' => '            $this->db->execute(\'UPDATE orders SET status = ? WHERE id = ?\', [\'cancelled\', $orderId]);',
                'replace' => '            foreach ($lines as $index => $line) {
                $this->inventory->releaseStock(
                    (int) $line[\'product_id\'],
                    (int) $line[\'warehouse_id\'],
                    (int) $line[\'quantity\'],
                    $order[\'reference\'] . \':\' . $index . \':cancel\',
                );
            }
            $this->db->execute(\'UPDATE orders SET status = ? WHERE id = ?\', [\'cancelled\', $orderId]);',
            ],
        ],
    ],
    [
        'commit' => 'c16',
        'kind' => 'fix',
        'fixes' => 'seeded-price-formula',
        'depth' => 'fixture-adjacent',
        'intent' => 'Restore deterministic seeded price variation',
        'edits' => [
            [
                'file' => 'fixtures/WorldSeeder.php',
                'search' => '500,',
                'replace' => '500 + (($i * 37) % 9000),',
                'occurrence' => 1,
            ],
        ],
    ],
    [
        'commit' => 'c17',
        'kind' => 'regression',
        'introduces' => 'boundary-no-transaction',
        'depth' => 'transaction-boundary',
        'intent' => 'The service transaction boundary is bypassed: operations execute without their transactional wrapper',
        'effectPath' => 'Deferred evidence: the mutation lives in src/Infra/NestedTransactionBoundary.php but its business evidence surfaces in order atomicity assertions (orders tests), because partial writes survive exceptions that the boundary no longer rolls back. Infrastructure and case-level isolation are unaffected — the case rollback still cleans the world.',
        'edits' => [
            [
                'file' => 'src/Infra/NestedTransactionBoundary.php',
                'search' => '$run = fn (): mixed => $this->transactions->transactional(static fn (): mixed => $operation());',
                'replace' => '$run = fn (): mixed => $operation();',
            ],
        ],
    ],
    [
        'commit' => 'c18',
        'kind' => 'fix',
        'fixes' => 'boundary-no-transaction',
        'depth' => 'transaction-boundary',
        'intent' => 'Restore the transactional wrapper around service operations',
        'edits' => [
            [
                'file' => 'src/Infra/NestedTransactionBoundary.php',
                'search' => '$run = fn (): mixed => $operation();',
                'replace' => '$run = fn (): mixed => $this->transactions->transactional(static fn (): mixed => $operation());',
            ],
        ],
    ],
    [
        'commit' => 'c19',
        'kind' => 'regression',
        'introduces' => 'seeded-stock-matrix-incomplete',
        'depth' => 'fixture-adjacent',
        'intent' => 'Stock seeding covers only the first warehouse',
        'effectPath' => 'Deferred evidence: the mutation lives in fixtures/WorldSeeder.php but its evidence surfaces in the seeded-stock-matrix completeness assertion, not in any service behavior directly. No domain service is touched.',
        'edits' => [
            [
                'file' => 'fixtures/WorldSeeder.php',
                'search' => 'foreach ($warehouseIds as $warehouseIndex => $warehouseId) {',
                'replace' => 'foreach (array_slice($warehouseIds, 0, 1) as $warehouseIndex => $warehouseId) {',
            ],
        ],
    ],
    [
        'commit' => 'c20',
        'kind' => 'fix',
        'fixes' => 'seeded-stock-matrix-incomplete',
        'depth' => 'fixture-adjacent',
        'intent' => 'Restore stock seeding across all warehouses',
        'edits' => [
            [
                'file' => 'fixtures/WorldSeeder.php',
                'search' => 'foreach (array_slice($warehouseIds, 0, 1) as $warehouseIndex => $warehouseId) {',
                'replace' => 'foreach ($warehouseIds as $warehouseIndex => $warehouseId) {',
            ],
        ],
    ],
];
