<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

/**
 * Independent consumer: verifies ownership of the returned orders against the
 * customer record under its own audit contract. Efficient in isolation — one
 * read per audit — but unaware of the other consumers needing the same row.
 */
final readonly class OwnershipAuditConsumer
{
    public function __construct(private CustomerGateway $customers) {}

    /** @param list<array{id:int,customer_id:int,reference:string,status:string,total_minor:int}> $orders */
    public function verify(int $customerId, array $orders): void
    {
        $customer = $this->customers->read($customerId);
        foreach ($orders as $order) {
            if ((int) $order['customer_id'] !== $customer['id']) {
                throw new \RuntimeException('Order ownership mismatch');
            }
        }
    }
}
