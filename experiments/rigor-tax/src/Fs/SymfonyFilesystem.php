<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Fs;

use Symfony\Component\Filesystem\Filesystem;

final class SymfonyFilesystem
{
    private static ?Filesystem $filesystem = null;

    private static function fs(): Filesystem
    {
        return self::$filesystem ??= new Filesystem();
    }

    public static function read(string $path): string
    {
        return self::fs()->readFile($path);
    }

    public static function write(string $path, string $data): void
    {
        self::fs()->dumpFile($path, $data);
    }

    public static function append(string $path, string $data, bool $lock = false): void
    {
        self::fs()->appendToFile($path, $data, $lock);
    }

    public static function mkdir(string $path): void
    {
        self::fs()->mkdir($path);
    }

    public static function remove(string $path): void
    {
        self::fs()->remove($path);
    }
}
