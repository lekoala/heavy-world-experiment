<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Fs;

use RuntimeException;

final class NativeAtomic
{
    public static function read(string $path): string
    {
        return NativeChecked::read($path);
    }

    public static function write(string $path, string $data): void
    {
        $dir = dirname($path);
        NativeChecked::mkdir($dir);
        $temporary = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(4)) . '.tmp';

        try {
            NativeChecked::write($temporary, $data);
            if (!@rename($temporary, $path)) {
                throw new RuntimeException("Cannot replace {$path} atomically");
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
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
