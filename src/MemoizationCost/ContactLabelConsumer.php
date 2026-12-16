<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

/**
 * Independent consumer: derives the display label of the customer for the
 * summary block. Its read is legitimate under its own rendering contract.
 */
final readonly class ContactLabelConsumer
{
    public function __construct(private CustomerGateway $customers) {}

    public function label(int $customerId): string
    {
        $customer = $this->customers->read($customerId);
        return $customer['name'] . ' <' . $customer['email'] . '>';
    }
}
