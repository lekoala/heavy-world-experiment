<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

/**
 * M1 redundant-read implementation without memoization: the Q2-shaped
 * negative control. Read demand grows linearly with the number of orders and
 * every demand reaches the database.
 */
final readonly class M1RedundantHistory extends AbstractMemoizationHistory
{
    public function history(int $customerId): array
    {
        $customer = $this->customer($customerId);
        $orders = $this->orderRows($customerId);
        $orderIds = array_map(static fn (array $order): int => (int) $order['id'], $orders);
        $linesByOrder = $this->lineRows($orderIds);
        $paymentByOrder = $this->paymentRows($orderIds);
        // Defensive ownership check repeated per order instead of being
        // hoisted: the customer row is re-read for every order, then the real
        // invariant is verified against the iterated order.
        foreach ($orders as $order) {
            $guard = $this->customer($customerId);
            if ((int) $order['customer_id'] !== $guard['id']) {
                throw new \RuntimeException('Order ownership mismatch');
            }
        }
        return self::assemble($customer, $orders, $linesByOrder, $paymentByOrder);
    }
}
