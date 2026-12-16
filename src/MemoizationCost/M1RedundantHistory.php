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
        // Plausible defensive ownership check repeated per order instead of
        // being hoisted: identical demand with identical parameters.
        foreach ($orders as $order) {
            $guard = $this->customer($customerId);
            if ($guard['id'] !== $customer['id']) {
                throw new \RuntimeException('Order ownership mismatch');
            }
        }
        return self::assemble($customer, $orders, $linesByOrder, $paymentByOrder);
    }
}
