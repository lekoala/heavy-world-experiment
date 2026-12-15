<?php

declare(strict_types=1);

use HeavyWorld\Infra\WorldCase;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

function orderFixtureIds(WorldCase $case): array
{
    $product = $case->catalog->productBySku('sku-00008');
    $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
    $customer = $case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00002@example.test']);
    return [(int) $product['id'], (int) $warehouse['id'], (int) $customer['id']];
}

return [
    test('a valid order is created with its total', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        $orderId = $case->orders->placeOrder('order-valid', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 2,
        ]]);
        $order = $case->orders->orderByReference('order-valid');
        expect($order['id'])->toBe($orderId);
        expect((int) $order['total_minor'])->toBeGreaterThan(0);
    }),

    test('a multi-line order is atomic when one line is invalid', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        $before = $case->inventory->available($product, $warehouse);
        expect(static fn () => $case->orders->placeOrder('order-atomic', $customer, [
            ['productId' => $product, 'warehouseId' => $warehouse, 'quantity' => 1],
            ['productId' => 99999999, 'warehouseId' => $warehouse, 'quantity' => 1],
        ]))->toThrow(RuntimeException::class, 'not orderable');
        expect($case->inventory->available($product, $warehouse))->toBe($before);
        expect((int) $case->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', ['order-atomic']))->toBe(0);
    }),

    test('cancelling an order restores reserved stock', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        $before = $case->inventory->available($product, $warehouse);
        $orderId = $case->orders->placeOrder('order-cancel', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 3,
        ]]);
        $case->orders->cancelOrder($orderId);
        expect($case->inventory->available($product, $warehouse))->toBe($before);
        expect($case->orders->orderByReference('order-cancel')['status'])->toBe('cancelled');
    }),

    test('payment confirmation changes a pending order to paid', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        $orderId = $case->orders->placeOrder('order-paid', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 1,
        ]]);
        $case->orders->confirmPayment($orderId);
        expect($case->orders->orderByReference('order-paid')['status'])->toBe('paid');
        expect((int) $case->db->fetchValue('SELECT COUNT(*) FROM payments WHERE order_id = ?', [$orderId]))->toBe(1);
    }),

    test('a paid order cannot be paid twice', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        $orderId = $case->orders->placeOrder('order-paid-twice', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 1,
        ]]);
        $case->orders->confirmPayment($orderId);
        expect(static fn () => $case->orders->confirmPayment($orderId))
            ->toThrow(RuntimeException::class, 'pending');
    }),

    test('a failed order does not expose partial lines', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        expect(static fn () => $case->orders->placeOrder('order-partial', $customer, [
            ['productId' => $product, 'warehouseId' => $warehouse, 'quantity' => 1],
            ['productId' => $product, 'warehouseId' => 99999999, 'quantity' => 1],
        ]))->toThrow(Throwable::class);
        expect((int) $case->db->fetchValue(
            'SELECT COUNT(*) FROM order_lines JOIN orders ON orders.id = order_lines.order_id WHERE orders.reference = ?',
            ['order-partial'],
        ))->toBe(0);
    }),

    test('an empty order is rejected before persistence', function (WorldCase $case): void {
        [, , $customer] = orderFixtureIds($case);
        expect(static fn () => $case->orders->placeOrder('empty-order', $customer, []))
            ->toThrow(RuntimeException::class, 'at least one line');
        expect((int) $case->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', ['empty-order']))->toBe(0);
    }),

    test('an order reference must remain unique', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        $line = ['productId' => $product, 'warehouseId' => $warehouse, 'quantity' => 1];
        $case->orders->placeOrder('unique-order', $customer, [$line]);
        expect(static fn () => $case->orders->placeOrder('unique-order', $customer, [$line]))->toThrow(Throwable::class);
        expect((int) $case->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', ['unique-order']))->toBe(1);
    }),

    test('cancelling an unknown order fails', function (WorldCase $case): void {
        expect(static fn () => $case->orders->cancelOrder(99999999))
            ->toThrow(RuntimeException::class, 'not found');
    }),

    test('a paid order cannot be cancelled', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        $orderId = $case->orders->placeOrder('paid-not-cancelled', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 1,
        ]]);
        $case->orders->confirmPayment($orderId);
        expect(static fn () => $case->orders->cancelOrder($orderId))
            ->toThrow(RuntimeException::class, 'pending');
    }),

    test('a confirmed payment stores the exact order total', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        $orderId = $case->orders->placeOrder('exact-payment', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 2,
        ]]);
        $case->orders->confirmPayment($orderId);
        $order = $case->orders->orderByReference('exact-payment');
        $amount = (int) $case->db->fetchValue('SELECT amount_minor FROM payments WHERE order_id = ?', [$orderId]);
        expect($amount)->toBe((int) $order['total_minor']);
    }),

    test('a multi-line order total is the sum of unit prices times quantities', function (WorldCase $case): void {
        $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $customer = $case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00005@example.test']);
        $first = $case->catalog->productBySku('sku-00011');
        $second = $case->catalog->productBySku('sku-00012');
        $case->orders->placeOrder('exact-total', (int) $customer['id'], [
            ['productId' => (int) $first['id'], 'warehouseId' => (int) $warehouse['id'], 'quantity' => 2],
            ['productId' => (int) $second['id'], 'warehouseId' => (int) $warehouse['id'], 'quantity' => 3],
        ]);
        $expected = (int) $first['price_minor'] * 2 + (int) $second['price_minor'] * 3;
        expect((int) $case->orders->orderByReference('exact-total')['total_minor'])->toBe($expected);
    }),

    test('orders use the deterministic application time', function (WorldCase $case): void {
        [$product, $warehouse, $customer] = orderFixtureIds($case);
        $case->orders->placeOrder('deterministic-time-order', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 1,
        ]]);
        expect((bool) $case->db->fetchValue('SELECT created_at = ? FROM orders WHERE reference = ?', [
            \HeavyWorld\Domain\Inventory::FIXED_TIME,
            'deterministic-time-order',
        ]))->toBeTrue();
    }),
];
