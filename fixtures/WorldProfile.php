<?php

declare(strict_types=1);

namespace HeavyWorld\Fixtures;

final readonly class WorldProfile
{
    private function __construct(
        public string $name,
        public int $categories,
        public int $products,
        public int $warehouses,
        public int $customers,
        public int $orders,
        public int $linesPerOrder,
    ) {}

    public static function probe(): self
    {
        return new self('probe', 1, 2, 1, 1, 1, 1);
    }

    public static function coordinationProbe(): self
    {
        return new self('coordination-probe', 2, 12, 1, 4, 0, 1);
    }

    public static function coordination(): self
    {
        return new self('coordination', 2, 50, 1, 8, 0, 1);
    }

    public static function representationProbe(): self
    {
        return new self('representation-probe', 2, 20, 1, 6, 12, 4);
    }

    public static function representation(): self
    {
        return new self('representation', 4, 50, 2, 20, 100, 10);
    }

    public static function small(): self
    {
        return new self('small', 10, 50, 2, 20, 100, 3);
    }

    public static function standard(): self
    {
        return new self('standard', 30, 500, 5, 200, 1000, 3);
    }

    public static function heavy(): self
    {
        return new self('heavy', 100, 2000, 10, 1000, 5000, 3);
    }

    public static function fromEnvironment(): self
    {
        return match (getenv('HEAVY_WORLD_PROFILE') ?: 'small') {
            'small' => self::small(),
            'standard' => self::standard(),
            'heavy' => self::heavy(),
            default => throw new \RuntimeException('Unknown HEAVY_WORLD_PROFILE'),
        };
    }
}
