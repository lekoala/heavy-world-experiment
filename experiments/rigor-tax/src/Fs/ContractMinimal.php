<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Fs;

final class ContractMinimal
{
    /**
     * Context-aware control: a completed artifact only needs a complete write,
     * while concurrently visible replacement needs atomic visibility. This is
     * not a reusable abstraction proposal; it makes the boundary explicit.
     */
    public static function writeForContext(string $path, string $data, string $context): void
    {
        if ($context === 'shared-cache' || $context === 'live-config' || $context === 'critical-state') {
            NativeAtomic::write($path, $data);
            return;
        }

        NativeChecked::write($path, $data);
    }

    public static function read(string $path): string
    {
        return NativeChecked::read($path);
    }

    public static function write(string $path, string $data): void
    {
        self::writeForContext($path, $data, 'completed-artifact');
    }

    public static function append(string $path, string $data, bool $lock = false): void
    {
        NativeChecked::append($path, $data, $lock);
    }

    public static function mkdir(string $path): void
    {
        NativeChecked::mkdir($path);
    }

    public static function remove(string $path): void
    {
        NativeChecked::remove($path);
    }
}
