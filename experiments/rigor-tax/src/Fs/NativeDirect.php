<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Fs;

final class NativeDirect
{
    public static function read(string $path): mixed
    {
        return file_get_contents($path);
    }

    public static function write(string $path, string $data): void
    {
        file_put_contents($path, $data);
    }

    public static function append(string $path, string $data, bool $lock = false): void
    {
        file_put_contents($path, $data, FILE_APPEND | ($lock ? LOCK_EX : 0));
    }

    public static function mkdir(string $path): void
    {
        mkdir($path, 0777, true);
    }

    public static function remove(string $path): void
    {
        if (is_dir($path)) {
            rmdir($path);
            return;
        }

        unlink($path);
    }
}
