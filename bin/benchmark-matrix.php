#!/usr/bin/env php
<?php

declare(strict_types=1);

$options = getopt('', ['profile::', 'workers::', 'strategies::', 'iterations::', 'out::']);
$profile = $options['profile'] ?? 'small';
$workers = (int) ($options['workers'] ?? 1);
$strategies = $options['strategies'] ?? 'a,b,c';
$iterations = max(1, (int) ($options['iterations'] ?? 3));
$out = $options['out'] ?? 'benchmarks/results/benchmark-matrix.json';
$root = dirname(__DIR__);

$runs = [];
for ($iteration = 1; $iteration <= $iterations; $iteration++) {
    $file = $root . '/benchmarks/results/matrix-iteration-' . $iteration . '.json';
    $command = sprintf(
        'cd %s && php bin/benchmark.php --profile=%s --workers=%d --strategies=%s --out=%s',
        escapeshellarg($root),
        escapeshellarg($profile),
        $workers,
        escapeshellarg($strategies),
        escapeshellarg($file),
    );
    exec($command, $lines, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException("Benchmark iteration {$iteration} failed:\n" . implode("\n", $lines));
    }
    $runs[] = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    unlink($file);
}

$postgres = null;
try {
    $pdo = new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
    );
    $postgres = $pdo->query('SHOW server_version')->fetchColumn();
} catch (Throwable) {
}

$summary = [];
foreach ($runs[0]['results'] as $index => $prototype) {
    $strategy = $prototype['strategy'];
    $walls = [];
    $cpus = [];
    $structural = [];
    $failed = [];
    $exits = [];
    foreach ($runs as $run) {
        $result = $run['results'][$index];
        if ($result['strategy'] !== $strategy) {
            throw new RuntimeException('Benchmark result ordering changed between iterations');
        }
        $walls[] = (float) $result['wallMs'];
        $cpus[] = (float) $result['childCpuMs'];
        $exits[] = $result['exitCode'];
        $failed[] = $result['runnerReport']['totals']['failed'] ?? null;
        foreach ($result['metrics'] as $key => $value) {
            $structural[$key][] = $value;
        }
    }

    $structuralSummary = [];
    foreach ($structural as $key => $values) {
        $unique = array_values(array_unique($values));
        $structuralSummary[$key] = count($unique) === 1
            ? ['value' => $unique[0], 'stable' => true]
            : ['values' => $values, 'stable' => false, 'median' => median($values)];
    }

    $summary[] = [
        'strategy' => $strategy,
        'exitCodes' => $exits,
        'failedTests' => $failed,
        'wallMs' => distribution($walls),
        'childCpuMs' => distribution($cpus),
        'metrics' => $structuralSummary,
    ];
}

file_put_contents($out, json_encode([
    'schemaVersion' => 1,
    'iterations' => $iterations,
    'profile' => $profile,
    'workers' => $workers,
    'strategies' => explode(',', $strategies),
    'environment' => $runs[0]['environment'] + ['postgresql' => $postgres],
    'summary' => $summary,
    'runs' => $runs,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

foreach ($summary as $result) {
    printf(
        "%s: wall median=%.1fms spread=%.1f%% worlds=%s seedSql=%s testSql=%s txSql=%s exits=%s failed=%s\n",
        $result['strategy'],
        $result['wallMs']['median'],
        $result['wallMs']['spreadPercent'],
        json_encode($result['metrics']['worldBuildCount']),
        json_encode($result['metrics']['seedSqlCount']),
        json_encode($result['metrics']['testSqlCount']),
        json_encode($result['metrics']['transactionSqlCount']),
        implode(',', $result['exitCodes']),
        implode(',', array_map(static fn($value) => (string) $value, $result['failedTests'])),
    );
}

/** @param list<int|float> $values */
function median(array $values): float
{
    sort($values, SORT_NUMERIC);
    $count = count($values);
    $middle = intdiv($count, 2);
    if ($count % 2 === 1) {
        return (float) $values[$middle];
    }
    return ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
}

/** @param list<int|float> $values */
function distribution(array $values): array
{
    $median = median($values);
    return [
        'values' => array_map(static fn($value) => round((float) $value, 3), $values),
        'median' => round($median, 3),
        'min' => round((float) min($values), 3),
        'max' => round((float) max($values), 3),
        'spreadPercent' => $median == 0.0 ? 0.0 : round((((float) max($values) - (float) min($values)) / $median) * 100, 2),
    ];
}
