<?php

declare(strict_types=1);

namespace HeavyWorld\QueryCost;

/**
 * Q2 repeated-read negative control: the Q0 shape plus a plausible ownership
 * guard re-reading the identical customer row inside the assembly loop. Query
 * count grows linearly but every repeated execution carries identical
 * parameters — the duplicate-read diagnostic signal.
 */
final readonly class Q2RepeatedReadOrderHistory extends AbstractOrderHistory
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
        // Plausible defensive ownership check, repeated per order instead of
        // being hoisted: identical SQL and identical parameters every time.
        foreach ($orders as $order) {
            $guard = $this->customer($customerId);
            if ($guard['id'] !== $customer['id']) {
                throw new \RuntimeException('Order ownership mismatch');
            }
        }
        return self::assemble($customer, $orders, $linesByOrder, $paymentByOrder);
    }
}
