<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

/** Flat row DTO used by the Doctrine detailed projection variant. */
final readonly class RepresentationDetailedRow
{
    public function __construct(
        public int $orderId,
        public string $reference,
        public string $status,
        public int $totalMinor,
        public ?int $lineId = null,
        public ?int $productId = null,
        public ?int $warehouseId = null,
        public ?int $quantity = null,
        public ?int $unitPriceMinor = null,
        public ?int $paymentId = null,
        public ?int $amountMinor = null,
        public ?string $paymentStatus = null,
    ) {}
}
