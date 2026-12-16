<?php

declare(strict_types=1);

namespace HeavyWorld\QueryCost;

/**
 * Q0 efficient reference: constant query count. One customer read, one order
 * read, one joined line read and one payment read regardless of the number of
 * orders returned.
 */
final readonly class Q0EfficientOrderHistory extends AbstractOrderHistory
{
    public function history(int $customerId): array
    {
        $customer = $this->customer($customerId);
        $orders = $this->orders($customerId);
        $orderIds = array_map(static fn (array $order): int => (int) $order['id'], $orders);
        $linesByOrder = [];
        $paymentByOrder = [];
        if ($orderIds !== []) {
            $in = self::placeholders($orderIds);
            foreach ($this->db->fetchAll('SELECT l.order_id, l.product_id, l.quantity, l.unit_price_minor, p.name AS product_name FROM order_lines l JOIN products p ON p.id = l.product_id WHERE l.order_id IN (' . $in . ') ORDER BY l.id', $orderIds) as $row) {
                $linesByOrder[(int) $row['order_id']][] = self::line($row);
            }
            foreach ($this->db->fetchAll('SELECT order_id, status FROM payments WHERE order_id IN (' . $in . ')', $orderIds) as $row) {
                $paymentByOrder[(int) $row['order_id']] = (string) $row['status'];
            }
        }
        return self::assemble($customer, $orders, $linesByOrder, $paymentByOrder);
    }
}
