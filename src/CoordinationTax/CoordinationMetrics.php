<?php

declare(strict_types=1);

namespace HeavyWorld\CoordinationTax;

use Kaly\Db\QueryEvent;

final class CoordinationMetrics
{
    public int $statementCount = 0;
    public float $statementMs = 0.0;
    public int $errorCount = 0;
    public int $criticalStatementCount = 0;
    public float $criticalStatementMs = 0.0;

    public function observe(QueryEvent $event): void
    {
        $this->statementCount++;
        $this->statementMs += $event->durationMs;
        if ($event->error !== null) {
            $this->errorCount++;
        }

        if (self::isCriticalStatement($event->sql)) {
            $this->criticalStatementCount++;
            $this->criticalStatementMs += $event->durationMs;
        }
    }

    public static function isCriticalStatement(string $sql): bool
    {
        $normalized = strtolower((string) preg_replace('/\s+/', ' ', trim($sql)));
        return str_contains($normalized, 'update stock_levels set reserved = reserved +');
    }

    /** @return array<string,int|float> */
    public function export(): array
    {
        return [
            'statementCount' => $this->statementCount,
            'statementMs' => round($this->statementMs, 3),
            'errorCount' => $this->errorCount,
            'criticalStatementCount' => $this->criticalStatementCount,
            'criticalStatementMs' => round($this->criticalStatementMs, 3),
        ];
    }
}
