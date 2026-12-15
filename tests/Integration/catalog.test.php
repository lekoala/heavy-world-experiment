<?php

declare(strict_types=1);

use HeavyWorld\Infra\WorldCase;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('the reference catalog has the expected categories and products', function (WorldCase $case): void {
        expect($case->countTable('categories'))->toBe($case->world->profile->categories);
        expect($case->countTable('products'))->toBe($case->world->profile->products);
    }),

    test('an active product can be ordered', function (WorldCase $case): void {
        $product = $case->catalog->productBySku('sku-00000');
        $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $customer = $case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00000@example.test']);
        $orderId = $case->orders->placeOrder('catalog-active-order', (int) $customer['id'], [[
            'productId' => (int) $product['id'],
            'warehouseId' => (int) $warehouse['id'],
            'quantity' => 1,
        ]]);
        expect($case->orders->orderByReference('catalog-active-order')['id'])->toBe($orderId);
    }),

    test('a deactivated product can no longer be ordered', function (WorldCase $case): void {
        $product = $case->catalog->productBySku('sku-00001');
        $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $customer = $case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00001@example.test']);
        $case->catalog->deactivateProduct((int) $product['id']);

        expect(static fn () => $case->orders->placeOrder('catalog-inactive-order', (int) $customer['id'], [[
            'productId' => (int) $product['id'],
            'warehouseId' => (int) $warehouse['id'],
            'quantity' => 1,
        ]]))->toThrow(RuntimeException::class, 'not orderable');
    }),

    test('a SKU must remain unique', function (WorldCase $case): void {
        expect(static fn () => $case->catalog->createProduct('sku-00000', 'Duplicate', 1, 100))
            ->toThrow(Throwable::class);
    }),

    test('changing the current price does not rewrite order history', function (WorldCase $case): void {
        $order = $case->orders->orderByReference('hw-order-000000');
        $line = $case->db->fetchOne('SELECT product_id, unit_price_minor FROM order_lines WHERE order_id = ? ORDER BY id LIMIT 1', [$order['id']]);
        $case->db->execute('UPDATE products SET price_minor = price_minor + 1000 WHERE id = ?', [$line['product_id']]);
        $unchanged = $case->db->fetchValue('SELECT unit_price_minor FROM order_lines WHERE order_id = ? ORDER BY id LIMIT 1', [$order['id']]);
        expect((int) $unchanged)->toBe((int) $line['unit_price_minor']);
    }),

    test('a category code must remain unique', function (WorldCase $case): void {
        expect(static fn () => $case->catalog->createCategory('cat-0000', 'Duplicate category'))
            ->toThrow(Throwable::class);
    }),

    test('a negative product price is rejected before persistence', function (WorldCase $case): void {
        $before = $case->countTable('products');
        expect(static fn () => $case->catalog->createProduct('negative-price', 'Negative', 1, -1))
            ->toThrow(RuntimeException::class, 'negative');
        expect($case->countTable('products'))->toBe($before);
    }),

    test('deactivating an unknown product fails', function (WorldCase $case): void {
        expect(static fn () => $case->catalog->deactivateProduct(99999999))
            ->toThrow(RuntimeException::class, 'not found');
    }),

    test('a product requires an existing category', function (WorldCase $case): void {
        expect(static fn () => $case->catalog->createProduct('missing-category', 'Missing category', 99999999, 100))
            ->toThrow(Throwable::class);
    }),

    test('a zero-price product can be ordered with a zero total', function (WorldCase $case): void {
        $category = $case->db->fetchOne('SELECT id FROM categories WHERE code = ?', ['cat-0000']);
        $customer = $case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00004@example.test']);
        $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $productId = $case->catalog->createProduct('free-product', 'Free product', (int) $category['id'], 0);
        $case->inventory->receiveStock($productId, (int) $warehouse['id'], 1, 'free-product-stock');
        $case->orders->placeOrder('free-order', (int) $customer['id'], [[
            'productId' => $productId,
            'warehouseId' => (int) $warehouse['id'],
            'quantity' => 1,
        ]]);
        expect((int) $case->orders->orderByReference('free-order')['total_minor'])->toBe(0);
    }),

    test('seeded products are distributed deterministically across categories', function (WorldCase $case): void {
        $expected = intdiv($case->world->profile->products + $case->world->profile->categories - 1, $case->world->profile->categories);
        $count = (int) $case->db->fetchValue(
            'SELECT COUNT(*) FROM products JOIN categories ON categories.id = products.category_id WHERE categories.code = ?',
            ['cat-0000'],
        );
        expect($count)->toBe($expected);
    }),

    test('seeded products are active by default', function (WorldCase $case): void {
        expect((int) $case->db->fetchValue('SELECT COUNT(*) FROM products WHERE active = FALSE'))->toBe(0);
    }),
];
