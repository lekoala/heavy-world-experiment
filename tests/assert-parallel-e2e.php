<?php

declare(strict_types=1);

/**
 * Structural contracts for the parallel-e2e experiment: the shape of
 * parallelization evidence — never absolute wall times.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/parallel-e2e.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$failures = [];

function p6(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$cellsRaw = $artifact['cells'] ?? [];
$cells = [];
if (is_array($cellsRaw)) {
    foreach ($cellsRaw as $cellRaw) {
        if (!is_array($cellRaw) || !is_string($cellRaw['variant'] ?? null) || !is_numeric($cellRaw['workers'] ?? null)) {
            continue;
        }
        // Normalize to typed values once; assertions below never touch mixed.
        $numeric = [];
        foreach (['wallMs', 'medianScenarioMs', 'worldBuildCumulativeMs', 'speedup', 'latencyMs'] as $key) {
            $value = $cellRaw[$key] ?? 0;
            $numeric[$key] = is_numeric($value) ? (float) $value : 0.0;
        }
        $integers = [];
        foreach (['exitCode', 'scenariosCompleted', 'scenariosRequested', 'workersSeen', 'restorations', 'skippedRestorations', 'sqlCount'] as $key) {
            $value = $cellRaw[$key] ?? 0;
            $integers[$key] = is_numeric($value) ? (int) $value : 0;
        }
        $cpuRaw = $cellRaw['cpuMs'] ?? null;
        $cells[] = [
            'variant' => $cellRaw['variant'],
            'workers' => (int) $cellRaw['workers'],
            'cpuMs' => is_numeric($cpuRaw) ? (float) $cpuRaw : null,
        ] + $numeric + $integers;
    }
}
$requested = (int) ($artifact['scenariosPerCell'] ?? 0);
p6($cells !== [], 'artifact contains cells', $failures);
if ($failures !== []) {
    fwrite(STDERR, 'ASSERT FAIL: artifact empty' . PHP_EOL);
    exit(1);
}

$find = static function (string $variant, int $workers, float $latency) use ($cells): ?array {
    foreach ($cells as $cell) {
        if ($cell['variant'] === $variant && $cell['workers'] === $workers && abs((float) $cell['latencyMs'] - $latency) < 0.01) {
            return $cell;
        }
    }
    return null;
};

$variants = [];
$latencies = [];
foreach ($cells as $cell) {
    $variants[$cell['variant']] = true;
    $latencies[(string) $cell['latencyMs']] = (float) $cell['latencyMs'];
    // Every cell ran its scenarios to completion.
    p6($cell['exitCode'] === 0, 'cell exits clean: ' . $cell['variant'], $failures);
    p6($cell['scenariosCompleted'] === $cell['scenariosRequested'], 'all scenarios complete: ' . $cell['variant'] . '-w' . $cell['workers'], $failures);
    p6($cell['workersSeen'] === min($cell['workers'], $requested), 'independent world per worker: ' . $cell['variant'] . '-w' . $cell['workers'], $failures);
    // Cumulative world-build cost multiplies with workers.
    p6($cell['worldBuildCumulativeMs'] > 0, 'world-build cost recorded', $failures);
    // CPU evidence recorded.
    p6($cell['cpuMs'] !== null && $cell['cpuMs'] > 0, 'process-tree CPU recorded', $failures);
}

foreach (array_keys($variants) as $variant) {
    foreach ($latencies as $latency) {
        $one = $find($variant, 1, $latency);
        $four = $find($variant, 4, $latency);
        if ($one === null || $four === null) {
            continue;
        }
        // Parallelism reduces wall time at 4 workers — smoke-level check only;
        // speedup ratios are scale- and noise-sensitive, never gated tightly.
        p6($four['speedup'] > 1.1, $variant . ' latency ' . $latency . ': wall time drops at 4 workers', $failures);
        // Fixture cost multiplication: cumulative world-build cost grows with workers.
        p6($four['worldBuildCumulativeMs'] > $one['worldBuildCumulativeMs'] * 1.5, $variant . ' latency ' . $latency . ': cumulative world-build cost multiplies with workers', $failures);
        // Parallelism redistributes identical work: exactly one restoration
        // event (real or skipped) per scenario, and identical SQL counts,
        // whatever the worker count.
        p6($four['restorations'] + $four['skippedRestorations'] === $four['scenariosRequested'], $variant . ' latency ' . $latency . ': one restoration decision per scenario at 4 workers', $failures);
        p6($four['sqlCount'] === $one['sqlCount'], $variant . ' latency ' . $latency . ': SQL work is constant across worker counts', $failures);
    }
}

// The hypothesis core: whatever the relative speedups, the click-through
// suite stays more expensive in absolute terms than the HTTP-preparation
// suite at every worker count — a good speedup is not a good architecture.
foreach ($latencies as $latency) {
    foreach ([1, 4] as $workers) {
        $b1 = $find('b1', $workers, $latency);
        $b3 = $find('b3', $workers, $latency);
        if ($b1 === null || $b3 === null) {
            continue;
        }
        // The sharper scale-independent fact: click-through scenarios cost
        // more per scenario than HTTP-preparation ones, whatever the worker
        // count. Wall-time ordering is reported, not gated.
        p6($b1['medianScenarioMs'] > $b3['medianScenarioMs'], 'latency ' . $latency . ' workers ' . $workers . ': b1 scenarios stay more expensive than b3 scenarios', $failures);
    }
}

// Latency inflates individual scenario durations: infrastructure sensitivity
// survives into the parallel regime.
$latencyValues = array_values($latencies);
if (count($latencyValues) >= 2) {
    $low = min($latencyValues);
    $high = max($latencyValues);
    $local = $find('b1', 1, $low);
    $injected = $find('b1', 1, $high);
    if ($local !== null && $injected !== null) {
        p6($injected['medianScenarioMs'] > $local['medianScenarioMs'] * 1.3, 'latency inflates scenario durations', $failures);
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'ASSERT FAIL: ' . $failure . PHP_EOL);
    }
    exit(1);
}
fwrite(STDOUT, 'parallel-e2e structural assertions passed' . PHP_EOL);
