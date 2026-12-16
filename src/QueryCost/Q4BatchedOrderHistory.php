<?php

declare(strict_types=1);

namespace HeavyWorld\QueryCost;

/**
 * Q4 legitimate batched loading: lines and payments load in fixed chunks of
 * 25 orders. Query count grows stepwise rather than staying constant — a
 * legitimate pattern a naive constant-count contract would wrongly flag.
 */
final readonly class Q4BatchedOrderHistory extends AbstractOrderHistory
{
    private const int CHUNK = 25;

    public function history(int $customerId): array
    {
        $customer = $this->customer($customerId);
        $orders = $this->orders($customerId);
        $orderIds = array_map(static fn (array $order): int => (int) $order['id'], $orders);
        $linesByOrder = [];
        $paymentByOrder = [];
        foreach (array_chunk($orderIds, self::CHUNK) as $chunk) {
            $in = self::placeholders($chunk);
            foreach ($this->db->fetchAll('SELECT l.order_id, l.product_id, l.quantity, l.unit_price_minor, p.name AS product_name FROM order_lines l JOIN products p ON p.id = l.product_id WHERE l.order_id IN (' . $in . ') ORDER BY l.id', array_values($chunk)) as $row) {
                $linesByOrder[(int) $row['order_id']][] = self::line($row);
            }
            foreach ($this->db->fetchAll('SELECT order_id, status FROM payments WHERE order_id IN (' . $in . ')', array_values($chunk)) as $row) {
                $paymentByOrder[(int) $row['order_id']] = (string) $row['status'];
            }
        }
        return self::assemble($customer, $orders, $linesByOrder, $paymentByOrder);
    }
}
