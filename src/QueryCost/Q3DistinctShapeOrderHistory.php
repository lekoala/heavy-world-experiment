<?php

declare(strict_types=1);

namespace HeavyWorld\QueryCost;

/**
 * Q3 distinct-shape negative control: per-order queries annotated with a
 * tracing comment carrying the order reference — a realistic observability
 * habit that defeats shape-level aggregation. Linear query count and linearly
 * growing distinct SQL shapes even though parameter fingerprints repeat.
 */
final readonly class Q3DistinctShapeOrderHistory extends AbstractOrderHistory
{
    public function history(int $customerId): array
    {
        $customer = $this->customer($customerId);
        $orders = $this->orders($customerId);
        $linesByOrder = [];
        $paymentByOrder = [];
        foreach ($orders as $order) {
            $orderId = (int) $order['id'];
            $trace = '/* order:' . (string) $order['reference'] . ' */ ';
            foreach ($this->db->fetchAll($trace . 'SELECT l.product_id, l.quantity, l.unit_price_minor, p.name AS product_name FROM order_lines l JOIN products p ON p.id = l.product_id WHERE l.order_id = ? ORDER BY l.id', [$orderId]) as $row) {
                $linesByOrder[$orderId][] = self::line($row);
            }
            $payment = $this->db->fetchOne($trace . 'SELECT status FROM payments WHERE order_id = ?', [$orderId]);
            if ($payment !== null) {
                $paymentByOrder[$orderId] = (string) $payment['status'];
            }
        }
        return self::assemble($customer, $orders, $linesByOrder, $paymentByOrder);
    }
}
