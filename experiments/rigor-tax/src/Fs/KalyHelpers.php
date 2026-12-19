<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Fs;

use Kaly\Util\Fs;

final class KalyHelpers
{
    public static function read(string $path): string
    {
        return Fs::getFile($path);
    }

    public static function write(string $path, string $data): void
    {
        Fs::putFile($path, $data);
    }

    // Kaly 0.21 deliberately exposes no general append helper; FileLogger owns
    // its concrete append+lock use case instead. The matrix records this cell
    // as not provided rather than inventing an upstream API.

    public static function mkdir(string $path): void
    {
        Fs::ensureDir($path);
    }

    public static function remove(string $path): void
    {
        Fs::removeDir($path);
    }
}
