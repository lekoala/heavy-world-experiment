<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

final class StaticStateProbe
{
    private static ?string $lastUser = null;
    private static int $writes = 0;

    public static function captureUser(string $user): void
    {
        self::$lastUser = $user;
        self::$writes++;
    }

    /** @return array{lastUser:?string,writes:int} */
    public static function snapshot(): array
    {
        return ['lastUser' => self::$lastUser, 'writes' => self::$writes];
    }

    public static function reset(): void
    {
        self::$lastUser = null;
    }
}
