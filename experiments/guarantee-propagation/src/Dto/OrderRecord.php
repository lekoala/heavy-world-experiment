<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Dto;

use HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError;

final readonly class OrderRecord
{
    public function __construct(
        public string $sku,
        public int $quantity,
        public int $unitPrice,
    ) {
        if ($sku === '') {
            throw new GuaranteeInputError('boundary', 'Record sku must be a non-empty string');
        }
        if ($quantity < 1) {
            throw new GuaranteeInputError('boundary', 'Record quantity must be a positive integer');
        }
        if ($unitPrice < 1) {
            throw new GuaranteeInputError('boundary', 'Record unitPrice must be a positive integer');
        }
    }

    /** @param array<array-key,mixed> $record */
    public static function fromArray(array $record, int $index): self
    {
        if (!array_key_exists('sku', $record) || !is_string($record['sku'])) {
            throw new GuaranteeInputError('boundary', "Record {$index} has no string sku");
        }
        if (!array_key_exists('quantity', $record) || !is_int($record['quantity'])) {
            throw new GuaranteeInputError('boundary', "Record {$index} has no integer quantity");
        }
        if (!array_key_exists('unitPrice', $record) || !is_int($record['unitPrice'])) {
            throw new GuaranteeInputError('boundary', "Record {$index} has no integer unitPrice");
        }

        try {
            return new self($record['sku'], $record['quantity'], $record['unitPrice']);
        } catch (GuaranteeInputError $e) {
            throw new GuaranteeInputError('boundary', "Record {$index} violates its contract", 0, $e);
        }
    }
}
