<?php

declare(strict_types=1);

namespace HeavyWorld\Domain;

use Kaly\Db\Database;
use RuntimeException;

final readonly class OrderService
{
    public function __construct(
        private Database $db,
        private TransactionBoundary $transactions,
        private Inventory $inventory,
    ) {}

    /**
     * @param list<array{productId:int,warehouseId:int,quantity:int}> $lines
     */
    public function placeOrder(string $reference, int $customerId, array $lines): int
    {
        return $this->transactions->transactional('order.place', function () use ($reference, $customerId, $lines): int {
            if ($lines === []) {
                throw new RuntimeException('An order requires at least one line');
            }
            $orderId = (int) $this->db->fetchValue(
                'INSERT INTO orders (reference, customer_id, status, total_minor, created_at) VALUES (?, ?, ?, 0, ?) RETURNING id',
                [$reference, $customerId, 'pending', Inventory::FIXED_TIME],
            );
            $total = 0;
            foreach ($lines as $index => $line) {
                $product = $this->db->fetchOne('SELECT id, price_minor, active FROM products WHERE id = ?', [$line['productId']]);
                if ($product === null || !(bool) $product['active']) {
                    throw new RuntimeException('Product is not orderable');
                }
                $lineReference = $reference . ':' . $index;
                $this->inventory->reserveStock($line['productId'], $line['warehouseId'], $line['quantity'], $lineReference);
                $unitPrice = (int) $product['price_minor'];
                $this->db->execute(
                    'INSERT INTO order_lines (order_id, product_id, warehouse_id, quantity, unit_price_minor) VALUES (?, ?, ?, ?, ?)',
                    [$orderId, $line['productId'], $line['warehouseId'], $line['quantity'], $unitPrice],
                );
                $total += $unitPrice * $line['quantity'];
            }
            $this->db->execute('UPDATE orders SET total_minor = ? WHERE id = ?', [$total, $orderId]);
            return $orderId;
        });
    }

    public function cancelOrder(int $orderId): void
    {
        $this->transactions->transactional('order.cancel', function () use ($orderId): void {
            $order = $this->db->fetchOne('SELECT reference, status FROM orders WHERE id = ?', [$orderId]);
            if ($order === null) {
                throw new RuntimeException('Order not found');
            }
            if ($order['status'] !== 'pending') {
                throw new RuntimeException('Only a pending order can be cancelled');
            }
            $lines = $this->db->fetchAll('SELECT product_id, warehouse_id, quantity FROM order_lines WHERE order_id = ? ORDER BY id', [$orderId]);
            foreach ($lines as $index => $line) {
                $this->inventory->releaseStock(
                    (int) $line['product_id'],
                    (int) $line['warehouse_id'],
                    (int) $line['quantity'],
                    $order['reference'] . ':' . $index . ':cancel',
                );
            }
            $this->db->execute('UPDATE orders SET status = ? WHERE id = ?', ['cancelled', $orderId]);
        });
    }

    public function confirmPayment(int $orderId): void
    {
        $this->transactions->transactional('order.confirmPayment', function () use ($orderId): void {
            $order = $this->db->fetchOne('SELECT status, total_minor FROM orders WHERE id = ?', [$orderId]);
            if ($order === null) {
                throw new RuntimeException('Order not found');
            }
            if ($order['status'] !== 'pending') {
                throw new RuntimeException('Only a pending order can be paid');
            }
            $this->db->execute(
                'INSERT INTO payments (order_id, amount_minor, status, created_at) VALUES (?, ?, ?, ?)',
                [$orderId, (int) $order['total_minor'], 'confirmed', Inventory::FIXED_TIME],
            );
            $this->db->execute('UPDATE orders SET status = ? WHERE id = ?', ['paid', $orderId]);
        });
    }

    /** @return array<string,mixed> */
    public function orderByReference(string $reference): array
    {
        $row = $this->db->fetchOne('SELECT * FROM orders WHERE reference = ?', [$reference]);
        if ($row === null) {
            throw new RuntimeException('Order not found: ' . $reference);
        }
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function ordersForCustomer(int $customerId, int $limit = 20): array
    {
        return $this->db->fetchAll(
            'SELECT id, reference, status, total_minor, created_at FROM orders WHERE customer_id = ? ORDER BY id LIMIT ?',
            [$customerId, $limit],
        );
    }
}
