<?php

declare(strict_types=1);

namespace HeavyWorld\ObservationTax;

/**
 * Probe-local SQL observation state.
 *
 * The strategy contract is deliberately explicit: o2 keeps only aggregate
 * structural counts, o3 adds aggregated timings, byte proxies and query
 * fingerprints, and o4 additionally retains per-event evidence. o0/o1 never
 * call these methods in the measured read path.
 */
final class SqlObservationState
{
    public int $statementCount = 0;
    public int $rowCount = 0;
    public int $columnValueCount = 0;
    public int $bytesProxy = 0;
    public float $driverMs = 0.0;
    /** @var array<string,int> */
    public array $fingerprintStatements = [];
    /** @var array<string,int> */
    public array $fingerprintRows = [];
    /** @var list<array<string,mixed>> */
    public array $events = [];

    public readonly bool $detailed;
    public readonly bool $retains;

    public function __construct(public readonly string $strategy)
    {
        $this->detailed = $strategy === 'o3' || $strategy === 'o4';
        $this->retains = $strategy === 'o4';
    }

    public function lightweightStatement(): void
    {
        $this->statementCount++;
    }

    /** @param array<array-key,mixed> $row */
    public function lightweightRow(array $row): void
    {
        $this->rowCount++;
        $this->columnValueCount += count($row);
    }

    public function detailedStatement(string $fingerprint): void
    {
        $this->statementCount++;
        $this->fingerprintStatements[$fingerprint] = ($this->fingerprintStatements[$fingerprint] ?? 0) + 1;
        if ($this->retains) {
            $this->events[] = [
                'type' => 'statement:start',
                'fingerprint' => $fingerprint,
            ];
        }
    }

    public function detailedDriverTime(float $startedNs): void
    {
        $this->driverMs += ((float) hrtime(true) - $startedNs) / 1e6;
    }

    /** @param array<array-key,mixed> $row */
    public function detailedRow(string $fingerprint, array $row, float $fetchStartedNs): void
    {
        $elapsedMs = ((float) hrtime(true) - $fetchStartedNs) / 1e6;
        $this->driverMs += $elapsedMs;
        $this->rowCount++;
        $this->columnValueCount += count($row);
        $this->fingerprintRows[$fingerprint] = ($this->fingerprintRows[$fingerprint] ?? 0) + 1;
        $bytes = 0;
        foreach ($row as $value) {
            $bytes += \HeavyWorld\RepresentationTax\TransferMetrics::scalarBytes($value) + 1;
        }
        $this->bytesProxy += $bytes;
        if ($this->retains) {
            $this->events[] = [
                'type' => 'row',
                'fingerprint' => $fingerprint,
                'width' => count($row),
                'bytesProxy' => $bytes,
                'fetchMs' => round($elapsedMs, precision: 6),
            ];
        }
    }

    /** @param array{rows:int,bytesProxy:int} $statementTotals */
    public function detailedStatementEnd(string $fingerprint, array $statementTotals): void
    {
        if (!$this->retains) {
            return;
        }
        $this->events[] = [
            'seq' => count($this->events) + 1,
            'type' => 'statement:end',
            'fingerprint' => $fingerprint,
            'rows' => $statementTotals['rows'],
            'bytesProxy' => $statementTotals['bytesProxy'],
        ];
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
        return [
            'strategy' => $this->strategy,
            'statementCount' => $this->statementCount,
            'rowCount' => $this->rowCount,
            'columnValueCount' => $this->columnValueCount,
            'bytesProxy' => $this->bytesProxy,
            'driverMs' => round($this->driverMs, precision: 3),
            'fingerprintStatements' => $this->fingerprintStatements,
            'fingerprintRows' => $this->fingerprintRows,
            'retainedEventCount' => count($this->events),
        ];
    }
}
