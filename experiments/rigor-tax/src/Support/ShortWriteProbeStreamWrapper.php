<?php

declare(strict_types=1);

namespace HeavyWorld\RigorTax\Support;

/**
 * Userland stream used only to probe file_put_contents() short-write API
 * semantics. It accepts a bounded first write and then refuses further bytes.
 */
final class ShortWriteProbeStreamWrapper
{
    public mixed $context;

    /** @var list<array{writeCalls:int,acceptedBytes:int}> */
    public static array $events = [];

    private int $remainingBudget = 3;
    private int $writeCalls = 0;
    private int $acceptedBytes = 0;

    /** @param resource|null $openedPath */
    public function stream_open(string $path, string $mode, int $options, mixed &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $this->writeCalls++;
        if ($this->remainingBudget <= 0) {
            return 0;
        }

        $written = min(strlen($data), $this->remainingBudget);
        $this->remainingBudget -= $written;
        $this->acceptedBytes += $written;

        return $written;
    }

    public function stream_close(): void
    {
        self::$events[] = [
            'writeCalls' => $this->writeCalls,
            'acceptedBytes' => $this->acceptedBytes,
        ];
    }
}
