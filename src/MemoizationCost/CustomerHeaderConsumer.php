<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

/**
 * Independent consumer: builds the customer header of the aggregate. It owns
 * no knowledge of other consumers and legitimately needs the customer row for
 * its own contract.
 */
final readonly class CustomerHeaderConsumer
{
    public function __construct(private CustomerGateway $customers) {}

    /** @return array{id:int,email:string,name:string} */
    public function header(int $customerId): array
    {
        return $this->customers->read($customerId);
    }
}
