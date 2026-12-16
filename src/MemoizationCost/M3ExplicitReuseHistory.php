<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

/**
 * M3 explicit reuse: the redundant demand is eliminated by reusing data
 * already available in memory, not by memoizing it. Structurally equivalent
 * outcomes to M2 with no cache lifetime, no entries and no hit/miss machinery.
 */
final readonly class M3ExplicitReuseHistory extends AbstractMemoizationHistory
{
    public function history(int $customerId): array
    {
        $customer = $this->customer($customerId);
        $orders = $this->orderRows($customerId);
        $orderIds = array_map(static fn (array $order): int => (int) $order['id'], $orders);
        $linesByOrder = $this->lineRows($orderIds);
        $paymentByOrder = $this->paymentRows($orderIds);
        // Same ownership contract as the redundant implementation, satisfied
        // by explicit reuse of the already available customer row: no repeated
        // read demand exists to be memoized.
        foreach ($orders as $order) {
            if ($customer['id'] !== $customerId) {
                throw new \RuntimeException('Order ownership mismatch');
            }
        }
        return self::assemble($customer, $orders, $linesByOrder, $paymentByOrder);
    }
}
