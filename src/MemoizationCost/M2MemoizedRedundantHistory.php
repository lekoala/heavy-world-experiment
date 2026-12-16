<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

/**
 * M2: the exact redundant logic of M1, with customer reads absorbed by scoped
 * memoization. Logical demand is unchanged; SQL execution collapses to the
 * efficient count. The central comparison of the experiment.
 */
final readonly class M2MemoizedRedundantHistory extends AbstractMemoizationHistory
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
