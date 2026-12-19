<?php

declare(strict_types=1);

namespace HeavyWorld\ObservationTax;

/** Probe-local tight-loop observation state. */
final class LoopObservationState
{
    /** @var array<string,int> */
    public array $operationCounts = [];
    /** @var array<string,float> */
    public array $operationMs = [];
    /** @var list<array<string,mixed>> */
    public array $events = [];

    public readonly bool $detailed;
    public readonly bool $retains;

    public function __construct(public readonly string $strategy)
    {
        $this->detailed = $strategy === 'o3' || $strategy === 'o4';
        $this->retains = $strategy === 'o4';
    }

    public function lightweightItem(): void
    {
        $this->operationCounts['item'] = ($this->operationCounts['item'] ?? 0) + 1;
    }

    public function detailedOperation(string $operation, float $startedNs): void
    {
        $elapsedMs = ((float) hrtime(true) - $startedNs) / 1e6;
        $this->operationCounts[$operation] = ($this->operationCounts[$operation] ?? 0) + 1;
        $this->operationMs[$operation] = ($this->operationMs[$operation] ?? 0.0) + $elapsedMs;
        if ($this->retains) {
            $this->events[] = [
                'type' => 'operation',
                'operation' => $operation,
                'durationMs' => round($elapsedMs, precision: 6),
            ];
        }
    }

    /** @return array{eventCount:int,jsonBytes:int,exportMs:float} */
    public function exportEvents(): array
    {
        $started = hrtime(true);
        $json = json_encode($this->events, JSON_THROW_ON_ERROR);
        return [
            'eventCount' => count($this->events),
            'jsonBytes' => strlen($json),
            'exportMs' => round(((float) hrtime(true) - $started) / 1e6, precision: 3),
        ];
    }

    /** @return array<string,mixed> */
    public function export(): array
    {
        $roundedMs = [];
        foreach ($this->operationMs as $operation => $value) {
            $roundedMs[$operation] = round($value, precision: 3);
        }
        return [
            'strategy' => $this->strategy,
            'operationCounts' => $this->operationCounts,
            'operationMs' => $roundedMs,
            'retainedEventCount' => count($this->events),
        ];
    }
}
