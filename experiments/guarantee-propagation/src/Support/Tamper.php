<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Support;

final class Tamper
{
    /** @param list<mixed> $records @return list<mixed> */
    public static function copyWithDefect(array $records, string $defect): array
    {
        $copy = json_decode(json_encode($records, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::applyInPlace($copy, $defect);

        return $copy;
    }

    /**
     * The harness intentionally performs untyped mutation. These expectations
     * belong to the defect injector, not to any production consumer contract.
     *
     * @mago-expect analysis:mixed-array-access — the defect injector intentionally mutates unknown record shapes.
     * @mago-expect analysis:mixed-array-assignment — the defect injector intentionally mutates unknown record shapes.
     * @param array<int,mixed> $records
     */
    public static function applyInPlace(array &$records, string $defect): void
    {
        if ($defect === 'missing-quantity') {
            unset($records[0]['quantity']);
            return;
        }
        if ($defect === 'null-quantity') {
            $records[0]['quantity'] = null;
            return;
        }
        if ($defect === 'numeric-string-quantity') {
            $records[0]['quantity'] = '2';
            return;
        }
        if ($defect === 'negative-quantity') {
            $records[0]['quantity'] = -1;
            return;
        }
        if ($defect === 'missing-unit-price') {
            unset($records[0]['unitPrice']);
            return;
        }
        if ($defect === 'null-unit-price') {
            $records[0]['unitPrice'] = null;
            return;
        }
        if ($defect === 'wrong-sku-type') {
            $records[0]['sku'] = 42;
            return;
        }
        if ($defect === 'empty-sku') {
            $records[0]['sku'] = '';
            return;
        }
        if ($defect === 'record-not-map') {
            $records[0] = ['sku-0001', 2, 500];
            return;
        }

        throw new GuaranteeInputError('harness', "Unknown injected defect {$defect}");
    }
}
