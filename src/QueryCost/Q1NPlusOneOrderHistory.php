<?php

declare(strict_types=1);

namespace HeavyWorld\QueryCost;

/**
 * Q1 N+1 negative control: plausible lazy loading written by hand. One query
 * per order for lines, one per line for the product, one per order for the
 * payment. Linear growth with distinct parameter sets per execution.
 */
final readonly class Q1NPlusOneOrderHistory extends AbstractOrderHistory
{
    public function history(int $customerId): array
    {
        $customer = $this->customer($customerId);
        $orders = $this->orders($customerId);
        $linesByOrder = [];
        $paymentByOrder = [];
        foreach ($orders as $order) {
            $orderId = (int) $order['id'];
            foreach ($this->db->fetchAll('SELECT product_id, quantity, unit_price_minor FROM order_lines WHERE order_id = ? ORDER BY id', [$orderId]) as $lineRow) {
                $product = $this->db->fetchOne('SELECT name FROM products WHERE id = ?', [(int) $lineRow['product_id']]);
                $linesByOrder[$orderId][] = self::line($lineRow + ['product_name' => (string) ($product['name'] ?? '')]);
            }
            $payment = $this->db->fetchOne('SELECT status FROM payments WHERE order_id = ?', [$orderId]);
            if ($payment !== null) {
                $paymentByOrder[$orderId] = (string) $payment['status'];
            }
        }
        return self::assemble($customer, $orders, $linesByOrder, $paymentByOrder);
    }
}
