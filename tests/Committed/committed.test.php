<?php

declare(strict_types=1);

use HeavyWorld\Infra\CommittedWorld;

use function Kaly\Tests\expect;
use function Kaly\Tests\skipIf;
use function Kaly\Tests\test;

$tests = [
    test('a truly committed world is visible on an independent connection', function (CommittedWorld $world): void {
        $connection = $world->schema->independentConnection();
        $statement = $connection->query('SELECT
            (SELECT COUNT(*) FROM categories) AS categories,
            (SELECT COUNT(*) FROM products) AS products,
            (SELECT COUNT(*) FROM orders) AS orders');
        if ($statement === false) {
            throw new RuntimeException('Unable to read committed counts');
        }
        $counts = $statement->fetch();
        if (!is_array($counts)) {
            throw new RuntimeException('Committed counts are missing');
        }
        expect((int) $counts['categories'])->toBe($world->profile->categories);
        expect((int) $counts['products'])->toBe($world->profile->products);
        expect((int) $counts['orders'])->toBe($world->profile->orders);
    }),

    test('committed rows participate in multi-connection locking', function (CommittedWorld $world): void {
        $row = $world->schema->db->fetchOne('SELECT product_id, warehouse_id FROM stock_levels ORDER BY product_id, warehouse_id LIMIT 1');
        $productId = (int) $row['product_id'];
        $warehouseId = (int) $row['warehouse_id'];
        $connection = $world->schema->independentConnection();

        $world->schema->transactions->begin();
        try {
            $world->schema->db->execute(
                'UPDATE stock_levels SET reserved = reserved + 1 WHERE product_id = ? AND warehouse_id = ?',
                [$productId, $warehouseId],
            );
            $connection->exec("SET lock_timeout = '100ms'");
            expect(static fn() => $connection->exec(
                'UPDATE stock_levels SET reserved = reserved + 1 WHERE product_id = ' . $productId . ' AND warehouse_id = ' . $warehouseId,
            ))->toThrow(PDOException::class, 'lock timeout');
        } finally {
            $world->schema->transactions->rollBack();
        }

        $lock = $connection->query(
            'SELECT product_id FROM stock_levels WHERE product_id = ' . $productId . ' AND warehouse_id = ' . $warehouseId . ' FOR UPDATE',
        );
        if ($lock === false) {
            throw new RuntimeException('Unable to probe the released row lock');
        }
        expect($lock->fetch() !== false)->toBeTrue();
    }),
];

return skipIf(getenv('HEAVY_WORLD_COMMITTED') !== '1', 'committed multi-connection probes are opt-in', $tests);
