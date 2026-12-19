<?php

declare(strict_types=1);

namespace HeavyWorld\Baseline;

use HeavyWorld\Baseline\Support\HeavyWorldTestCase;
use RuntimeException;
use Throwable;

final class CatalogTest extends HeavyWorldTestCase
{
    public function testReferenceCatalogHasExpectedCategoriesAndProducts(): void
    {
        self::assertSame($this->case->world->profile->categories, $this->case->countTable('categories'));
        self::assertSame($this->case->world->profile->products, $this->case->countTable('products'));
    }

    public function testActiveProductCanBeOrdered(): void
    {
        $product = $this->case->catalog->productBySku('sku-00000');
        $warehouse = $this->case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $customer = $this->case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00000@example.test']);
        $orderId = $this->case->orders->placeOrder('catalog-active-order', (int) $customer['id'], [[
            'productId' => (int) $product['id'],
            'warehouseId' => (int) $warehouse['id'],
            'quantity' => 1,
        ]]);
        self::assertSame($orderId, $this->case->orders->orderByReference('catalog-active-order')['id']);
    }

    public function testDeactivatedProductCanNoLongerBeOrdered(): void
    {
        $product = $this->case->catalog->productBySku('sku-00001');
        $warehouse = $this->case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $customer = $this->case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00001@example.test']);
        $this->case->catalog->deactivateProduct((int) $product['id']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not orderable');
        $this->case->orders->placeOrder('catalog-inactive-order', (int) $customer['id'], [[
            'productId' => (int) $product['id'],
            'warehouseId' => (int) $warehouse['id'],
            'quantity' => 1,
        ]]);
    }

    public function testSkuMustRemainUnique(): void
    {
        $this->expectException(Throwable::class);
        $this->case->catalog->createProduct('sku-00000', 'Duplicate', 1, 100);
    }

    public function testChangingCurrentPriceDoesNotRewriteOrderHistory(): void
    {
        $order = $this->case->orders->orderByReference('hw-order-000000');
        $line = $this->case->db->fetchOne('SELECT product_id, unit_price_minor FROM order_lines WHERE order_id = ? ORDER BY id LIMIT 1', [$order['id']]);
        $this->case->db->execute('UPDATE products SET price_minor = price_minor + 1000 WHERE id = ?', [$line['product_id']]);
        $unchanged = $this->case->db->fetchValue('SELECT unit_price_minor FROM order_lines WHERE order_id = ? ORDER BY id LIMIT 1', [$order['id']]);
        self::assertSame((int) $line['unit_price_minor'], (int) $unchanged);
    }

    public function testCategoryCodeMustRemainUnique(): void
    {
        $this->expectException(Throwable::class);
        $this->case->catalog->createCategory('cat-0000', 'Duplicate category');
    }

    public function testNegativeProductPriceIsRejectedBeforePersistence(): void
    {
        $before = $this->case->countTable('products');
        try {
            $this->case->catalog->createProduct('negative-price', 'Negative', 1, -1);
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('negative', $error->getMessage());
        }
        self::assertSame($before, $this->case->countTable('products'));
    }

    public function testDeactivatingUnknownProductFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not found');
        $this->case->catalog->deactivateProduct(99999999);
    }

    public function testProductRequiresExistingCategory(): void
    {
        $this->expectException(Throwable::class);
        $this->case->catalog->createProduct('missing-category', 'Missing category', 99999999, 100);
    }

    public function testZeroPriceProductCanBeOrderedWithZeroTotal(): void
    {
        $category = $this->case->db->fetchOne('SELECT id FROM categories WHERE code = ?', ['cat-0000']);
        $customer = $this->case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00004@example.test']);
        $warehouse = $this->case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $productId = $this->case->catalog->createProduct('free-product', 'Free product', (int) $category['id'], 0);
        $this->case->inventory->receiveStock($productId, (int) $warehouse['id'], 1, 'free-product-stock');
        $this->case->orders->placeOrder('free-order', (int) $customer['id'], [[
            'productId' => $productId,
            'warehouseId' => (int) $warehouse['id'],
            'quantity' => 1,
        ]]);
        self::assertSame(0, (int) $this->case->orders->orderByReference('free-order')['total_minor']);
    }

    public function testSeededProductsAreDistributedDeterministicallyAcrossCategories(): void
    {
        $profile = $this->case->world->profile;
        $expected = intdiv($profile->products + $profile->categories - 1, $profile->categories);
        $count = (int) $this->case->db->fetchValue(
            'SELECT COUNT(*) FROM products JOIN categories ON categories.id = products.category_id WHERE categories.code = ?',
            ['cat-0000'],
        );
        self::assertSame($expected, $count);
    }

    public function testSeededProductsAreActiveByDefault(): void
    {
        self::assertSame(0, (int) $this->case->db->fetchValue('SELECT COUNT(*) FROM products WHERE active = FALSE'));
    }

    public function testSeededProductPricesAreDeterministic(): void
    {
        // The reference world derives each product price from its index with
        // a fixed formula; the kaly suite checks the same behavior in its
        // isolation scenarios. Both suites must cover it — a suite that
        // cannot detect a fixture-adjacent regression cannot be compared on
        // targeting quality for that regression.
        $product = $this->case->catalog->productBySku('sku-00013');
        self::assertSame(500 + ((13 * 37) % 9000), (int) $product['price_minor']);
    }
}
