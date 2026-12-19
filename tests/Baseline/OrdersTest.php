<?php

declare(strict_types=1);

namespace HeavyWorld\Baseline;

use HeavyWorld\Baseline\Support\HeavyWorldTestCase;
use HeavyWorld\Domain\Inventory;
use RuntimeException;
use Throwable;

final class OrdersTest extends HeavyWorldTestCase
{
    /** @return array{int,int,int} */
    private function fixtureIds(): array
    {
        $product = $this->case->catalog->productBySku('sku-00008');
        $warehouse = $this->case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $customer = $this->case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00002@example.test']);
        return [(int) $product['id'], (int) $warehouse['id'], (int) $customer['id']];
    }

    public function testValidOrderIsCreatedWithItsTotal(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        $orderId = $this->case->orders->placeOrder('order-valid', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 2,
        ]]);
        $order = $this->case->orders->orderByReference('order-valid');
        self::assertSame($orderId, $order['id']);
        self::assertGreaterThan(0, (int) $order['total_minor']);
    }

    public function testMultiLineOrderIsAtomicWhenOneLineIsInvalid(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        $before = $this->case->inventory->available($product, $warehouse);
        try {
            $this->case->orders->placeOrder('order-atomic', $customer, [
                ['productId' => $product, 'warehouseId' => $warehouse, 'quantity' => 1],
                ['productId' => 99999999, 'warehouseId' => $warehouse, 'quantity' => 1],
            ]);
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('not orderable', $error->getMessage());
        }
        self::assertSame($before, $this->case->inventory->available($product, $warehouse));
        self::assertSame(0, (int) $this->case->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', ['order-atomic']));
    }

    public function testCancellingOrderRestoresReservedStock(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        $before = $this->case->inventory->available($product, $warehouse);
        $orderId = $this->case->orders->placeOrder('order-cancel', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 3,
        ]]);
        $this->case->orders->cancelOrder($orderId);
        self::assertSame($before, $this->case->inventory->available($product, $warehouse));
        self::assertSame('cancelled', $this->case->orders->orderByReference('order-cancel')['status']);
    }

    public function testPaymentConfirmationChangesPendingOrderToPaid(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        $orderId = $this->case->orders->placeOrder('order-paid', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 1,
        ]]);
        $this->case->orders->confirmPayment($orderId);
        self::assertSame('paid', $this->case->orders->orderByReference('order-paid')['status']);
        self::assertSame(1, (int) $this->case->db->fetchValue('SELECT COUNT(*) FROM payments WHERE order_id = ?', [$orderId]));
    }

    public function testPaidOrderCannotBePaidTwice(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        $orderId = $this->case->orders->placeOrder('order-paid-twice', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 1,
        ]]);
        $this->case->orders->confirmPayment($orderId);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pending');
        $this->case->orders->confirmPayment($orderId);
    }

    public function testFailedOrderDoesNotExposePartialLines(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        try {
            $this->case->orders->placeOrder('order-partial', $customer, [
                ['productId' => $product, 'warehouseId' => $warehouse, 'quantity' => 1],
                ['productId' => $product, 'warehouseId' => 99999999, 'quantity' => 1],
            ]);
            self::fail('Expected an exception');
        } catch (Throwable) {
            // expected
        }
        self::assertSame(0, (int) $this->case->db->fetchValue(
            'SELECT COUNT(*) FROM order_lines JOIN orders ON orders.id = order_lines.order_id WHERE orders.reference = ?',
            ['order-partial'],
        ));
    }

    public function testEmptyOrderIsRejectedBeforePersistence(): void
    {
        [, , $customer] = $this->fixtureIds();
        try {
            $this->case->orders->placeOrder('empty-order', $customer, []);
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('at least one line', $error->getMessage());
        }
        self::assertSame(0, (int) $this->case->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', ['empty-order']));
    }

    public function testOrderReferenceMustRemainUnique(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        $line = ['productId' => $product, 'warehouseId' => $warehouse, 'quantity' => 1];
        $this->case->orders->placeOrder('unique-order', $customer, [$line]);
        try {
            $this->case->orders->placeOrder('unique-order', $customer, [$line]);
            self::fail('Expected an exception');
        } catch (Throwable) {
            // expected
        }
        self::assertSame(1, (int) $this->case->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', ['unique-order']));
    }

    public function testCancellingUnknownOrderFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not found');
        $this->case->orders->cancelOrder(99999999);
    }

    public function testPaidOrderCannotBeCancelled(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        $orderId = $this->case->orders->placeOrder('paid-not-cancelled', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 1,
        ]]);
        $this->case->orders->confirmPayment($orderId);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pending');
        $this->case->orders->cancelOrder($orderId);
    }

    public function testConfirmedPaymentStoresExactOrderTotal(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        $orderId = $this->case->orders->placeOrder('exact-payment', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 2,
        ]]);
        $this->case->orders->confirmPayment($orderId);
        $order = $this->case->orders->orderByReference('exact-payment');
        $amount = (int) $this->case->db->fetchValue('SELECT amount_minor FROM payments WHERE order_id = ?', [$orderId]);
        self::assertSame((int) $order['total_minor'], $amount);
    }

    public function testMultiLineOrderTotalIsSumOfUnitPricesTimesQuantities(): void
    {
        $warehouse = $this->case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $customer = $this->case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00005@example.test']);
        $first = $this->case->catalog->productBySku('sku-00011');
        $second = $this->case->catalog->productBySku('sku-00012');
        $this->case->orders->placeOrder('exact-total', (int) $customer['id'], [
            ['productId' => (int) $first['id'], 'warehouseId' => (int) $warehouse['id'], 'quantity' => 2],
            ['productId' => (int) $second['id'], 'warehouseId' => (int) $warehouse['id'], 'quantity' => 3],
        ]);
        $expected = (int) $first['price_minor'] * 2 + (int) $second['price_minor'] * 3;
        self::assertSame($expected, (int) $this->case->orders->orderByReference('exact-total')['total_minor']);
    }

    public function testOrdersUseDeterministicApplicationTime(): void
    {
        [$product, $warehouse, $customer] = $this->fixtureIds();
        $this->case->orders->placeOrder('deterministic-time-order', $customer, [[
            'productId' => $product,
            'warehouseId' => $warehouse,
            'quantity' => 1,
        ]]);
        self::assertTrue((bool) $this->case->db->fetchValue('SELECT created_at = ? FROM orders WHERE reference = ?', [
            Inventory::FIXED_TIME,
            'deterministic-time-order',
        ]));
    }
}
