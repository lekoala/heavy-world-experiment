<?php

declare(strict_types=1);

namespace HeavyWorld\CoordinationTax;

use RuntimeException;

/** @internal Typed configuration passed to one coordination worker process. */
final readonly class CoordinationWorkerConfig
{
    /** @param array<array-key,mixed> $world */
    private function __construct(
        public string $schema,
        public array $world,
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
        return new self(
            self::stringValue($config, 'schema'),
            $world,
            self::stringValue($config, 'distribution'),
            self::stringValue($config, 'workShape'),
            self::stringValue($config, 'variant'),
            self::intValue($config, 'workers'),
            self::intValue($config, 'workerId'),
            self::intValue($config, 'operationsTotal'),
            self::floatValue($config, 'workMs'),
            self::intValue($config, 'maxAttempts'),
            self::stringValue($config, 'referencePrefix'),
            self::stringValue($config, 'readyFile'),
            self::stringValue($config, 'startFile'),
        );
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
