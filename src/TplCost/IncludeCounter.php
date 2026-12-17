<?php

declare(strict_types=1);

namespace HeavyWorld\TplCost;

/**
 * Process-local include/render mechanism counter for the template-cost
 * experiment. Generated native fixtures increment it explicitly, so the
 * per-render include count is instrumented rather than estimated.
 *
 * @internal
 */
final class IncludeCounter
{
    public static int $includes = 0;
    public static int $buffers = 0;
    public static int $calls = 0;

    public static function reset(): void
    {
        self::$includes = 0;
        self::$buffers = 0;
        self::$calls = 0;
    }
}
