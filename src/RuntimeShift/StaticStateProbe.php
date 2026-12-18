<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

final class StaticStateProbe
{
    private static ?string $firstUser = null;
    private static ?string $lastUser = null;
    private static int $writes = 0;
    private static int $totalWrites = 0;

    public static function captureUser(string $user): void
    {
        self::$firstUser ??= $user;
        self::$lastUser = $user;
        self::$writes++;
        self::$totalWrites++;
    }

    /** @return array{firstUser:?string,lastUser:?string,writes:int,totalWrites:int} */
    public static function snapshot(): array
    {
        return [
            'firstUser' => self::$firstUser,
            'lastUser' => self::$lastUser,
            'writes' => self::$writes,
            'totalWrites' => self::$totalWrites,
        ];
    }

    public static function reset(): void
    {
        self::$firstUser = null;
        self::$lastUser = null;
        self::$writes = 0;
    }
}
