<?php

declare(strict_types=1);

namespace HeavyWorld\Infra;

use Kaly\Db\QueryEvent;

final class SqlMetrics
{
    public int $worldBuildCount = 0;
    public int $seedSqlCount = 0;
    public int $testSqlCount = 0;
    public int $transactionSqlCount = 0;
    public int $connectionCount = 0;
    public float $seedDurationMs = 0.0;
    public float $testDurationMs = 0.0;
    public string $phase = 'setup';

    public function observe(QueryEvent $event): void
    {
        if ($this->phase === 'seed') {
            $this->seedSqlCount++;
            $this->seedDurationMs += $event->durationMs;
            return;
        }
        if ($this->phase === 'test') {
            $this->testSqlCount++;
            $this->testDurationMs += $event->durationMs;
        }
    }

    public function transactionStatement(): void
    {
        $this->transactionSqlCount++;
    }

    /** @return array<string,int|float|string> */
    public function export(): array
    {
        return [
            'worldBuildCount' => $this->worldBuildCount,
            'seedSqlCount' => $this->seedSqlCount,
            'testSqlCount' => $this->testSqlCount,
            'transactionSqlCount' => $this->transactionSqlCount,
            'connectionCount' => $this->connectionCount,
            'seedDurationMs' => round($this->seedDurationMs, 3),
            'testDurationMs' => round($this->testDurationMs, 3),
            'peakMemoryBytes' => memory_get_peak_usage(true),
        ];
    }
}
