<?php

declare(strict_types=1);

/**
 * P6 — Parallel E2E matrix harness.
 *
 * Matrix: preparation variant (b1 click-through, b3 HTTP preparation) x
 * workers (1, 2, 4) x infrastructure (local, injected latency). Each cell
 * runs the parallel-e2e spec through the stock Playwright runner — no custom
 * scheduler. Evidence per cell: wall time, process-tree CPU, individual
 * scenario durations, cumulative world-build cost, restoration count and
 * durations (contention evidence), SQL work. Speedup alone is not the
 * question; the hypothesis is that an inefficient suite can show better
 * relative parallelization gains while staying more expensive in absolute.
 *
 * Usage: php bin/parallel-e2e.php [--scenarios=12] [--latency-ms=2] [--out=path] [--cells=b1:1:0,...]
 */

$options = getopt('', ['scenarios::', 'latency-ms::', 'out::', 'cells::', 'replications::']);
$scenarios = max(1, (int) ($options['scenarios'] ?? 12));
$latencyMs = (float) ($options['latency-ms'] ?? 2);
$out = (string) ($options['out'] ?? 'benchmarks/results/parallel-e2e.json');
// Independent repetitions of the headline cells: the N scenarios of a cell
// are not N independent measurements of the suite speedup.
$replications = max(0, (int) ($options['replications'] ?? 0));

$cells = [];
if (isset($options['cells'])) {
    foreach (explode(',', (string) $options['cells']) as $spec) {
        [$variant, $workers, $latency] = explode(':', $spec);
        $cells[] = ['variant' => $variant, 'workers' => (int) $workers, 'latency' => (float) $latency];
    }
} else {
    foreach (['b1', 'b3'] as $variant) {
        foreach ([1, 2, 4] as $workers) {
            foreach ([0.0, $latencyMs] as $latency) {
                $cells[] = ['variant' => $variant, 'workers' => $workers, 'latency' => $latency];
            }
        }
    }
}
// Replication cells run locally only: the headline speedup comparison.
for ($rep = 1; $rep <= $replications; $rep++) {
    foreach (['b1', 'b3'] as $variant) {
        foreach ([1, 4] as $workers) {
            $cells[] = ['variant' => $variant, 'workers' => $workers, 'latency' => 0.0, 'replication' => $rep];
        }
    }
}

$root = dirname(__DIR__);
$results = [];

foreach ($cells as $cell) {
    $tag = sprintf('%s-w%d-l%s', $cell['variant'], $cell['workers'], str_replace('.', 'p', (string) $cell['latency']));
    if (isset($cell['replication'])) {
        $tag .= '-rep' . $cell['replication'];
    }
    $dir = sys_get_temp_dir() . '/p6-' . $tag . '-' . bin2hex(random_bytes(4));
    @mkdir($dir, 0777, true);
    $scenariosFile = $dir . '/scenarios.jsonl';
    $cpuFile = $dir . '/cpu.txt';

    $envPrefix = sprintf(
        'HWXP_P6_VARIANT=%s HWXP_LATENCY_MS=%s HWXP_P6_SCENARIOS=%d HWXP_P6_OUT=%s',
        escapeshellarg($cell['variant']),
        escapeshellarg((string) $cell['latency']),
        $scenarios,
        escapeshellarg($scenariosFile),
    );
    $inner = $envPrefix . ' npx playwright test tests/browser/parallel-e2e.spec.mjs --workers=' . $cell['workers'];
    if (is_file('/usr/bin/time')) {
        // Environment assignments must precede the time binary: anything
        // after it is interpreted as the command to execute.
        $command = sprintf(
            'cd %s && %s /usr/bin/time -o %s -f %%Ux%%S npx playwright test tests/browser/parallel-e2e.spec.mjs --workers=%d',
            escapeshellarg($root),
            $envPrefix,
            escapeshellarg($cpuFile),
            $cell['workers'],
        );
    } else {
        // Fallback without GNU time: bash TIMEFORMAT writes userxsys at the
        // end of stderr; playwright output is noisy, so match the last line.
        $command = sprintf(
            'cd %s && bash -c %s 2>%s',
            escapeshellarg($root),
            escapeshellarg('TIMEFORMAT=' . escapeshellarg('%Ux%S') . '; time ' . $inner),
            escapeshellarg($cpuFile),
        );
    }
    fwrite(STDOUT, "cell {$tag}: running {$scenarios} scenarios...\n");
    $start = microtime(true);
    exec($command . ' 2>&1', $output, $exitCode);
    $wallMs = (microtime(true) - $start) * 1000.0;
    if ($exitCode !== 0) {
        fwrite(STDOUT, "cell {$tag}: playwright exited {$exitCode}\n" . implode("\n", array_slice($output, -25)) . "\n");
    }

    $rows = [];
    if (is_file($scenariosFile)) {
        foreach (file($scenariosFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
    }

    // CPU of the whole process tree (user+sys, seconds x-encoded).
    $cpuMs = null;
    if (is_file($cpuFile)) {
        $raw = trim((string) file_get_contents($cpuFile));
        // GNU time writes one line; the bash fallback may interleave with
        // command stderr, so take the last userxsys-looking line.
        foreach (array_reverse(explode("\n", $raw)) as $line) {
            $parts = explode('x', trim($line));
            if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                $cpuMs = ((float) $parts[0] + (float) $parts[1]) * 1000.0;
                break;
            }
        }
    }

    // Per-worker database-side evidence.
    $worldInitTotalMs = 0.0;
    $workersSeen = 0;
    $restorations = 0;
    $skippedRestorations = 0;
    $restorationMs = 0.0;
    $applicationSqlCount = 0;
    $initialWorldBuilds = 0;
    $httpExecutionMs = 0.0;
    $restorationDurations = [];
    foreach (glob($dir . '/worker-*.json') ?: [] as $workerFile) {
        $worker = json_decode((string) file_get_contents($workerFile), true);
        if (is_array($worker)) {
            $workersSeen++;
            $worldInitTotalMs += (float) ($worker['worldInitMs'] ?? 0);
        }
    }
    foreach (glob($dir . '/events-*.jsonl') ?: [] as $eventsFile) {
        foreach (file($eventsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $event = json_decode($line, true);
            if (!is_array($event)) {
                continue;
            }
            $duration = (float) ($event['durationMs'] ?? 0);
            if (($event['type'] ?? '') === 'world_build' && ($event['reason'] ?? null) === 'initial') {
                $initialWorldBuilds++;
            }
            if (($event['type'] ?? '') === 'restoration_skipped') {
                $skippedRestorations++;
            }
            if (($event['type'] ?? '') === 'restoration') {
                $restorations++;
                $restorationMs += $duration;
                $restorationDurations[] = $duration;
            }
            if (($event['type'] ?? '') === 'http_execution') {
                $applicationSqlCount += (int) ($event['sqlCount'] ?? 0);
                $httpExecutionMs += $duration;
            }
        }
    }

    sort($restorationDurations);
    $medianRestorationMs = $restorationDurations === [] ? 0.0 : $restorationDurations[(int) ((count($restorationDurations) - 1) / 2)];

    $scenarioTotals = array_map(static fn (array $r): float => (float) ($r['totalMs'] ?? 0), $rows);
    sort($scenarioTotals);
    $medianScenarioMs = $scenarioTotals === [] ? 0.0 : $scenarioTotals[(int) ((count($scenarioTotals) - 1) / 2)];

    $results[$tag] = [
        'variant' => $cell['variant'],
        'workers' => $cell['workers'],
        'latencyMs' => $cell['latency'],
        'replication' => $cell['replication'] ?? null,
        'scenariosRequested' => $scenarios,
        'scenariosCompleted' => count($rows),
        'exitCode' => $exitCode,
        'wallMs' => round($wallMs, 1),
        'cpuMs' => $cpuMs === null ? null : round($cpuMs, 1),
        'medianScenarioMs' => round($medianScenarioMs, 1),
        'worldBuildCumulativeMs' => round($worldInitTotalMs, 1),
        'workersSeen' => $workersSeen,
        'restorations' => $restorations,
        'skippedRestorations' => $skippedRestorations,
        'restorationTotalMs' => round($restorationMs, 1),
        'medianRestorationMs' => round($medianRestorationMs, 1),
        // Scope: HTTP application execution only — excludes fixture seeding,
        // restoration and transaction control inside /control endpoints,
        // which the server's test-phase instrumentation never sees.
        'applicationSqlCount' => $applicationSqlCount,
        'initialWorldBuilds' => $initialWorldBuilds,
        'httpExecutionMs' => round($httpExecutionMs, 1),
        'scenarioTotalsMs' => array_map(static fn (float $v): float => round($v, 1), $scenarioTotals),
    ];

    // Keep the cell evidence small: scenario rows are aggregated already.
    array_map('unlink', glob($dir . '/worker-*.json') ?: []);
}

// Derived: speedup and efficiency relative to the 1-worker cell of the same
// variant and latency. Relative speedup is NOT suite quality — the artifact
// keeps absolute wall and cumulative costs beside it for exactly that reason.
foreach ($results as $tag => &$cell) {
    if (($cell['replication'] ?? null) !== null) {
        $baseTag = sprintf('%s-w1-l0-rep%d', $cell['variant'], $cell['replication']);
    } else {
        $baseTag = sprintf('%s-w1-l%s', $cell['variant'], str_replace('.', 'p', (string) $cell['latencyMs']));
    }
    $base = $results[$baseTag] ?? null;
    if ($base !== null && $base['wallMs'] > 0) {
        $cell['speedup'] = round($base['wallMs'] / $cell['wallMs'], 2);
        $cell['parallelEfficiency'] = round($cell['speedup'] / $cell['workers'], 2);
    }
}
unset($cell);

// Replication summary: per-repetition speedups of the headline cells, so the
// report can distinguish a repeatable effect from a single-run artifact.
$replicationSummary = [];
foreach ($results as $cell) {
    $rep = $cell['replication'] ?? null;
    if ($rep === null || $cell['workers'] !== 4 || !isset($cell['speedup'])) {
        continue;
    }
    $replicationSummary[$cell['variant']][] = $cell['speedup'];
}
foreach ($replicationSummary as $variant => $speedups) {
    sort($speedups);
    $replicationSummary[$variant] = [
        'speedups' => $speedups,
        'median' => round($speedups[(int) ((count($speedups) - 1) / 2)], 2),
        'replications' => count($speedups),
    ];
}

$artifact = [
    'suite' => 'parallel-e2e',
    'generatedAt' => gmdate('c'),
    'environment' => ['php' => PHP_VERSION],
    'matrix' => 'variant(b1,b3) x workers(1,2,4) x infrastructure(local, injected latency); independent world per worker',
    'hypothesis' => 'an inefficient suite can show better relative parallelization gains than an optimized one while remaining more expensive in absolute terms',
    'scenariosPerCell' => $scenarios,
    'replicationSummary' => $replicationSummary,
    'cells' => $results,
];
@mkdir(dirname($out), 0777, true);
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDOUT, 'parallel-e2e written to ' . $out . PHP_EOL);
