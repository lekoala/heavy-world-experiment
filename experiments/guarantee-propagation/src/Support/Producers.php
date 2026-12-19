<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Support;

use LogicException;

final class Producers
{
    /** @return list<array{sku:string,quantity:int,unitPrice:int}> */
    public static function seedRecords(int $count): array
    {
        $records = [];
        for ($i = 1; $i <= $count; $i++) {
            $records[] = [
                'sku' => sprintf('sku-%04d', $i),
                'quantity' => ($i % 5) + 1,
                'unitPrice' => 500 + (($i * 37) % 400),
            ];
        }

        return $records;
    }

    /**
     * Simulates data crossing an untrusted external boundary. The shape may be
     * correct in the valid case, but the consumer has no contractual reason to
     * trust it.
     *
     * @return list<mixed>
     */
    public static function external(int $count): array
    {
        /** @var list<mixed> $decoded */
        $decoded = json_decode(
            json_encode(self::seedRecords($count), JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return $decoded;
    }

    /**
     * A trusted internal producer. It validates construction cheaply where the
     * values are created, so downstream consumers may treat its documented
     * output contract as established inside the validity perimeter of this
     * experiment.
     *
     * @return list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}>
     */
    public static function internal(int $count): array
    {
        $records = [];
        foreach (self::seedRecords($count) as $record) {
            $records[] = self::establishedRecord($record['sku'], $record['quantity'], $record['unitPrice']);
        }

        return $records;
    }


    /**
     * Representation-specific trusted producer for the DTO implementation.
     * Construction itself is the establishment point.
     *
     * @return list<\HeavyWorld\GuaranteePropagation\Dto\OrderRecord>
     */
    public static function internalDtos(int $count): array
    {
        $records = [];
        foreach (self::seedRecords($count) as $record) {
            $records[] = new \HeavyWorld\GuaranteePropagation\Dto\OrderRecord(
                $record['sku'],
                $record['quantity'],
                $record['unitPrice'],
            );
        }

        return $records;
    }

    /** @return array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int} */
    private static function establishedRecord(string $sku, int $quantity, int $unitPrice): array
    {
        if ($sku === '' || $quantity < 1 || $unitPrice < 1) {
            throw new LogicException('Internal producer invariant broken');
        }

        return [
            'sku' => $sku,
            'quantity' => $quantity,
            'unitPrice' => $unitPrice,
        ];
    }
}
