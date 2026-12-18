<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

/** Aggregate row DTO used by the Doctrine summary projection variant. */
final readonly class RepresentationSummaryRow
{
    public function __construct(
        public int $orderId,
        public string $reference,
        public string $status,
        public int $totalMinor,
        public int $lineCount = 0,
        public int $quantityTotal = 0,
        public int $paymentAttemptCount = 0,
        public int $confirmedPaymentMinor = 0,
    ) {}
}
