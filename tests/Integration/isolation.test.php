<?php

declare(strict_types=1);

use HeavyWorld\Infra\SharedWorld;
use HeavyWorld\Infra\WorldCase;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

/** @return array{WorldCase,WorldCase} */
function isolatedCasePair(SharedWorld $world, Closure $firstProbe): array
{
    $first = WorldCase::open($world);
    try {
        $firstProbe($first);
    } finally {
        $first->close();
    }

    return [$first, WorldCase::open($world)];
}

return [
    test('the reference world starts intact', function (WorldCase $case): void {
        expect($case->countTable('orders'))->toBe($case->world->profile->orders);
        expect($case->countTable('customers'))->toBe($case->world->profile->customers);
    }),

    test('deleting mutable reference data is isolated', function (SharedWorld $world): void {
        [, $second] = isolatedCasePair($world, function (WorldCase $case): void {
            $case->db->execute('DELETE FROM stock_movements');
            expect($case->countTable('stock_movements'))->toBe(0);
        });
        try {
            expect($second->countTable('stock_movements'))->toBeGreaterThan(0);
        } finally {
            $second->close();
        }
    }),

    test('creating a new order is isolated', function (SharedWorld $world): void {
        [, $second] = isolatedCasePair($world, function (WorldCase $case): void {
            $product = $case->catalog->productBySku('sku-00009');
            $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
            $customer = $case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00003@example.test']);
            $case->orders->placeOrder('isolated-order', (int) $customer['id'], [[
                'productId' => (int) $product['id'],
                'warehouseId' => (int) $warehouse['id'],
                'quantity' => 1,
            ]]);
            expect((int) $case->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', ['isolated-order']))->toBe(1);
        });
        try {
            expect((int) $second->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', ['isolated-order']))->toBe(0);
        } finally {
            $second->close();
        }
    }),

    test('a constraint violation can be recovered by case rollback', function (SharedWorld $world): void {
        [, $second] = isolatedCasePair($world, function (WorldCase $case): void {
            expect(static fn () => $case->db->execute('INSERT INTO customers (email, name) VALUES (?, ?)', ['customer-00000@example.test', 'Duplicate']))
                ->toThrow(Throwable::class);
        });
        try {
            expect($second->countTable('customers'))->toBe($world->profile->customers);
            expect((int) $second->db->fetchValue('SELECT 1'))->toBe(1);
        } finally {
            $second->close();
        }
    }),

    test('transactional service errors do not poison the shared world', function (WorldCase $case): void {
        $product = $case->catalog->productBySku('sku-00010');
        $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        expect(static fn () => $case->inventory->transferStock((int) $product['id'], (int) $warehouse['id'], (int) $warehouse['id'], 1, 'bad-transfer'))
            ->toThrow(RuntimeException::class, 'Invalid transfer');
        expect($case->countTable('orders'))->toBe($case->world->profile->orders);
    }),

    test('the seeded stock matrix is complete', function (WorldCase $case): void {
        expect($case->countTable('stock_levels'))->toBe($case->world->profile->products * $case->world->profile->warehouses);
    }),

    test('seeded orders have the configured number of lines', function (WorldCase $case): void {
        expect($case->countTable('order_lines'))->toBe($case->world->profile->orders * $case->world->profile->linesPerOrder);
    }),

    test('the seeded world starts without payments', function (WorldCase $case): void {
        expect($case->countTable('payments'))->toBe(0);
    }),

    test('a product price mutation does not cross the case boundary', function (SharedWorld $world): void {
        [, $second] = isolatedCasePair($world, function (WorldCase $case): void {
            $product = $case->catalog->productBySku('sku-00013');
            $case->db->execute('UPDATE products SET price_minor = price_minor + 1 WHERE id = ?', [$product['id']]);
        });
        try {
            $product = $second->catalog->productBySku('sku-00013');
            expect((int) $product['price_minor'])->toBe(500 + ((13 * 37) % 9000));
        } finally {
            $second->close();
        }
    }),

    test('a created customer does not cross the case boundary', function (SharedWorld $world): void {
        [, $second] = isolatedCasePair($world, function (WorldCase $case): void {
            $case->customers->register('isolated-customer@example.test', 'Isolated customer');
        });
        try {
            expect((int) $second->db->fetchValue('SELECT COUNT(*) FROM customers WHERE email = ?', ['isolated-customer@example.test']))->toBe(0);
        } finally {
            $second->close();
        }
    }),

    test('a stock reservation does not cross the case boundary', function (SharedWorld $world): void {
        $expected = null;
        [, $second] = isolatedCasePair($world, function (WorldCase $case) use (&$expected): void {
            $product = $case->catalog->productBySku('sku-00014');
            $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
            $expected = $case->inventory->available((int) $product['id'], (int) $warehouse['id']);
            $case->inventory->reserveStock((int) $product['id'], (int) $warehouse['id'], 9, 'isolated-reservation');
        });
        try {
            $product = $second->catalog->productBySku('sku-00014');
            $warehouse = $second->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
            expect($second->inventory->available((int) $product['id'], (int) $warehouse['id']))->toBe($expected);
        } finally {
            $second->close();
        }
    }),

    test('an order status mutation does not cross the case boundary', function (SharedWorld $world): void {
        [, $second] = isolatedCasePair($world, function (WorldCase $case): void {
            $order = $case->orders->orderByReference('hw-order-000000');
            $case->orders->cancelOrder((int) $order['id']);
        });
        try {
            expect($second->orders->orderByReference('hw-order-000000')['status'])->toBe('pending');
        } finally {
            $second->close();
        }
    }),
];
