<?php

declare(strict_types=1);

namespace HeavyWorld\CoordinationTax;

use RuntimeException;

/** @internal Typed configuration passed to one coordination worker process. */
final readonly class CoordinationWorkerConfig
{
    /**
     * @param array<array-key,mixed> $world
     * @param list<list<array{productId:int,quantity:int,warehouseId:int}>> $operationPlan
     */
    private function __construct(
        public string $schema,
        public array $world,
        public array $operationPlan,
        public int $seed,
        public string $distribution,
        public string $workShape,
        public string $variant,
        public int $workers,
        public int $workerId,
        public int $operationsTotal,
        public float $workMs,
        public int $maxAttempts,
        public string $referencePrefix,
        public string $readyFile,
        public string $startFile,
    ) {}

    /** @param array<string,mixed> $config */
    public static function fromArray(array $config): self
    {
        $world = $config['world'] ?? null;
        if (!is_array($world)) {
            throw new RuntimeException('Coordination worker config lacks world metadata');
        }
        $operationPlan = self::operationPlanValue($config);
        $operationsTotal = self::intValue($config, 'operationsTotal');
        if (count($operationPlan) !== $operationsTotal) {
            throw new RuntimeException('Coordination operation plan size does not match operationsTotal');
        }
        return new self(
            self::stringValue($config, 'schema'),
            $world,
            $operationPlan,
            self::intValue($config, 'seed'),
            self::stringValue($config, 'distribution'),
            self::stringValue($config, 'workShape'),
            self::stringValue($config, 'variant'),
            self::intValue($config, 'workers'),
            self::intValue($config, 'workerId'),
            $operationsTotal,
            self::floatValue($config, 'workMs'),
            self::intValue($config, 'maxAttempts'),
            self::stringValue($config, 'referencePrefix'),
            self::stringValue($config, 'readyFile'),
            self::stringValue($config, 'startFile'),
        );
    }

    /**
     * @param array<string,mixed> $config
     * @return list<list<array{productId:int,quantity:int,warehouseId:int}>>
     */
    private static function operationPlanValue(array $config): array
    {
        $value = $config['operationPlan'] ?? null;
        if (!is_array($value)) {
            throw new RuntimeException('Coordination worker config lacks operation plan');
        }
        $plan = [];
        foreach ($value as $operation => $linesValue) {
            if (!is_int($operation) || $operation !== count($plan) || !is_array($linesValue)) {
                throw new RuntimeException('Coordination operation plan must be a contiguous list of line lists');
            }
            $lines = [];
            foreach ($linesValue as $lineValue) {
                if (!is_array($lineValue)) {
                    throw new RuntimeException('Coordination operation plan contains an invalid line');
                }
                $lines[] = [
                    'productId' => self::lineInt($lineValue, 'productId'),
                    'quantity' => self::lineInt($lineValue, 'quantity'),
                    'warehouseId' => self::lineInt($lineValue, 'warehouseId'),
                ];
            }
            if ($lines === []) {
                throw new RuntimeException('Coordination operation plan contains an empty operation');
            }
            $plan[] = $lines;
        }
        return $plan;
    }

    /** @param array<array-key,mixed> $line */
    private static function lineInt(array $line, string $key): int
    {
        $value = $line[$key] ?? null;
        if (!is_int($value) || $value < 1) {
            throw new RuntimeException('Coordination operation line lacks positive integer field: ' . $key);
        }
        return $value;
    }

    /** @param array<string,mixed> $config */
    private static function stringValue(array $config, string $key): string
    {
        $value = $config[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('Coordination worker config lacks string field: ' . $key);
        }
        return $value;
    }

    /** @param array<string,mixed> $config */
    private static function intValue(array $config, string $key): int
    {
        $value = $config[$key] ?? null;
        if (!is_int($value)) {
            throw new RuntimeException('Coordination worker config lacks integer field: ' . $key);
        }
        return $value;
    }

    /** @param array<string,mixed> $config */
    private static function floatValue(array $config, string $key): float
    {
        $value = $config[$key] ?? null;
        if (!is_float($value) && !is_int($value)) {
            throw new RuntimeException('Coordination worker config lacks numeric field: ' . $key);
        }
        return (float) $value;
    }
}
