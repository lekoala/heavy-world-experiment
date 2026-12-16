<?php

declare(strict_types=1);

namespace HeavyWorld\DiCost;

/**
 * Process-wide counter incremented by every generated service constructor:
 * the structural evidence of how many objects were actually built.
 *
 * @internal experiment-local
 */
final class InstantiationRegistry
{
    private static int $count = 0;

    public static function increment(): void
    {
        self::$count++;
    }

    public static function count(): int
    {
        return self::$count;
    }

    public static function reset(): void
    {
        self::$count = 0;
    }
}
