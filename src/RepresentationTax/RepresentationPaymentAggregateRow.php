<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

/** Payment aggregate row DTO used by the Doctrine multi-collection summary projection. */
final readonly class RepresentationPaymentAggregateRow
{
    public function __construct(
        public int $orderId,
        public int $paymentAttemptCount,
        public int $confirmedPaymentMinor,
    ) {}
}
