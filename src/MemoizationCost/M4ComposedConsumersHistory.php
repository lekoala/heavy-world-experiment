<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

use Kaly\Db\Database;

/**
 * M4 legitimate independent composition: three consumers each need the same
 * customer row under their own contracts, none aware of the others. No
 * consumer is inefficient; the redundant demand emerges from composition
 * itself. Memoization is evaluated here without artificial coupling: the
 * gateway is shared, the consumers are not modified.
 */
final readonly class M4ComposedConsumersHistory extends AbstractMemoizationHistory
{
    private CustomerHeaderConsumer $header;

    private OwnershipAuditConsumer $audit;

    private ContactLabelConsumer $label;

    public function __construct(Database $db, DemandRecorder $demand, CustomerGateway $customers)
    {
        parent::__construct($db, $demand, $customers);
        $this->header = new CustomerHeaderConsumer($customers);
        $this->audit = new OwnershipAuditConsumer($customers);
        $this->label = new ContactLabelConsumer($customers);
    }

    public function history(int $customerId): array
    {
        $customer = $this->header->header($customerId);
        $orders = $this->orderRows($customerId);
        $orderIds = array_map(static fn (array $order): int => (int) $order['id'], $orders);
        $linesByOrder = $this->lineRows($orderIds);
        $paymentByOrder = $this->paymentRows($orderIds);
        $this->audit->verify($customerId, $orders);
        // Cross-consumer consistency invariant: the label derived from the
        // contact consumer's own independent read must agree with the header
        // consumer's customer row. A scoped cache serving a stale row to one
        // consumer and a fresh row to another would fail here — the label is
        // a real input to an observable verification.
        $label = $this->label->label($customerId);
        $expected = $customer['name'] . ' <' . $customer['email'] . '>';
        if ($label !== $expected) {
            throw new \RuntimeException('Inconsistent customer data across consumers');
        }
        return self::assemble($customer, $orders, $linesByOrder, $paymentByOrder);
    }
}
