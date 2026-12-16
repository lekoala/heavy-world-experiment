<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

/**
 * Experiment-local logical demand recorder. Counts read requests issued by
 * application code, independently of whether they reach the database. This is
 * the smallest extension capable of observing demand separately from SQL
 * execution: it is a counter, not a cache and not a shared abstraction.
 */
final class DemandRecorder
{
    private int $total = 0;

    /** @var array<string,int> */
    private array $byOperation = [];

    public function request(string $operation): void
    {
        $this->total++;
        $this->byOperation[$operation] = ($this->byOperation[$operation] ?? 0) + 1;
    }

    /** @return array{total:int,byOperation:array<string,int>} */
    public function snapshot(): array
    {
        return ['total' => $this->total, 'byOperation' => $this->byOperation];
    }

    public function reset(): void
    {
        $this->total = 0;
        $this->byOperation = [];
    }
}
