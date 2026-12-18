<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

final class RuntimeMetrics
{
    public int $applicationBuilds = 0;
    public int $containerBuilds = 0;
    public int $serviceGraphBuilds = 0;
    public int $serviceGraphNodes = 0;
    public int $resets = 0;
    public int $resetFailures = 0;
    public int $servicesReset = 0;
    public int $servicesRebuilt = 0;
    public int $connectionsCreated = 0;
    public int $connectionsReused = 0;
    public int $connectionsReleased = 0;
    public int $sqlStatements = 0;
    public int $transactionControlStatements = 0;
    public int $temporaryAllocations = 0;
    public int $rollbackRecoveries = 0;

    /** @var array<string,float> */
    private array $phaseTotalsMs = [];

    /** @var array<string,int> */
    private array $phaseCounts = [];

    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function measure(string $phase, callable $operation): mixed
    {
        $started = hrtime(true);
        try {
            return $operation();
        } finally {
            $this->recordPhase($phase, ((float) hrtime(true) - $started) / 1e6);
        }
    }

    public function recordPhase(string $phase, float $durationMs): void
    {
        $this->phaseTotalsMs[$phase] = ($this->phaseTotalsMs[$phase] ?? 0.0) + $durationMs;
        $this->phaseCounts[$phase] = ($this->phaseCounts[$phase] ?? 0) + 1;
    }

    /** @return array<string,mixed> */
    public function export(): array
    {
        return [
            'applicationBuilds' => $this->applicationBuilds,
            'containerBuilds' => $this->containerBuilds,
            'serviceGraphBuilds' => $this->serviceGraphBuilds,
            'serviceGraphNodes' => $this->serviceGraphNodes,
            'resets' => $this->resets,
            'resetFailures' => $this->resetFailures,
            'servicesReset' => $this->servicesReset,
            'servicesRebuilt' => $this->servicesRebuilt,
            'connectionsCreated' => $this->connectionsCreated,
            'connectionsReused' => $this->connectionsReused,
            'connectionsReleased' => $this->connectionsReleased,
            'sqlStatements' => $this->sqlStatements,
            'transactionControlStatements' => $this->transactionControlStatements,
            'temporaryAllocations' => $this->temporaryAllocations,
            'rollbackRecoveries' => $this->rollbackRecoveries,
            'phasesMs' => array_map(static fn(float $v): float => round($v, 4), $this->phaseTotalsMs),
            'phaseCounts' => $this->phaseCounts,
            'memoryBytes' => memory_get_usage(true),
            'peakMemoryBytes' => memory_get_peak_usage(true),
        ];
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @return array<string,mixed>
     */
    public static function diff(array $before, array $after): array
    {
        /** @var array<string,mixed> $diff */
        $diff = [];
        foreach ($after as $key => $value) {
            if (is_int($value) && isset($before[$key]) && is_int($before[$key])) {
                $diff[$key] = $value - $before[$key];
            } elseif (is_array($value) && isset($before[$key]) && is_array($before[$key])) {
                $nested = [];
                foreach ($value as $nestedKey => $nestedValue) {
                    $beforeNestedValue = $before[$key][$nestedKey] ?? 0;
                    if (is_numeric($nestedValue) && is_numeric($beforeNestedValue)) {
                        $nested[$nestedKey] = round((float) $nestedValue - (float) $beforeNestedValue, 4);
                    }
                }
                $diff[$key] = $nested;
            } else {
                $diff[$key] = $value;
            }
        }
        return $diff;
    }
}
