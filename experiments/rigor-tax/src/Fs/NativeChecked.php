<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Fs;

use RuntimeException;

final class NativeChecked
{
    public static function read(string $path): string
    {
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Cannot read file {$path}");
        }

        return $content;
    }

    public static function write(string $path, string $data): void
    {
        $written = @file_put_contents($path, $data);
        if ($written !== strlen($data)) {
            throw new RuntimeException("Cannot write file {$path} completely");
        }
    }

    public static function append(string $path, string $data, bool $lock = false): void
    {
        $written = @file_put_contents($path, $data, FILE_APPEND | ($lock ? LOCK_EX : 0));
        if ($written !== strlen($data)) {
            throw new RuntimeException("Cannot append to file {$path} completely");
        }
    }

    public static function mkdir(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException("Cannot create directory {$path}");
        }
    }

    public static function remove(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (!is_dir($path) || is_link($path)) {
            if (!@unlink($path)) {
                throw new RuntimeException("Cannot remove file {$path}");
            }
            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            throw new RuntimeException("Cannot scan directory {$path}");
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::remove($path . '/' . $entry);
        }
        if (!@rmdir($path)) {
            throw new RuntimeException("Cannot remove directory {$path}");
        }
    }
}
