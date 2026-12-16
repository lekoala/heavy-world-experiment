<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

/**
 * M0 efficient reference, no memoization: constant read demand. Equivalent to
 * the P2 Q0 shape with demand instrumentation added.
 */
final readonly class M0EfficientHistory extends AbstractMemoizationHistory
{
    public function history(int $customerId): array
    {
        $customer = $this->customer($customerId);
        $orders = $this->orderRows($customerId);
        $orderIds = array_map(static fn (array $order): int => (int) $order['id'], $orders);
        self::verifyOwnership($customer, $orders);
        return self::assemble($customer, $orders, $this->lineRows($orderIds), $this->paymentRows($orderIds));
    }
}
