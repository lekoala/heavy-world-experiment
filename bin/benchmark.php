#!/usr/bin/env php
<?php

declare(strict_types=1);

$options = getopt('', ['profile::', 'workers::', 'strategies::', 'out::']);
$profile = $options['profile'] ?? 'small';
$workers = (int) ($options['workers'] ?? 1);
$strategies = explode(',', $options['strategies'] ?? 'a,b,c');
$out = $options['out'] ?? 'benchmarks/results/benchmark.json';
$root = dirname(__DIR__);
$raw = $root . '/benchmarks/results/raw';
if (!is_dir($raw)) {
    mkdir($raw, 0777, true);
}

$results = [];
foreach ($strategies as $strategy) {
    foreach (glob($raw . '/heavy-world-*.json') ?: [] as $file) {
        unlink($file);
    }

    $jsonReport = $root . '/benchmarks/results/kaly-tests-' . $strategy . '.json';
    @unlink($jsonReport);
    $wallStart = microtime(true);
    $cpuStart = childCpuSeconds();
    $command = sprintf(
        'cd %s && HEAVY_WORLD_STRATEGY=%s HEAVY_WORLD_PROFILE=%s php vendor/bin/kaly-tests --bootstrap=vendor/autoload.php --tests=tests/Integration --workers=%d --json=%s 2>&1',
        escapeshellarg($root),
        escapeshellarg($strategy),
        escapeshellarg($profile),
        $workers,
        escapeshellarg($jsonReport),
    );
    exec($command, $lines, $exitCode);
    $wallMs = (microtime(true) - $wallStart) * 1000;
    $cpuMs = (childCpuSeconds() - $cpuStart) * 1000;

    $workerMetrics = [];
    foreach (glob($raw . '/heavy-world-*.json') ?: [] as $file) {
        $workerMetrics[] = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    $totals = [
        'worldBuildCount' => 0,
        'seedSqlCount' => 0,
        'testSqlCount' => 0,
        'transactionSqlCount' => 0,
        'connectionCount' => 0,
        'seedDurationMs' => 0.0,
        'testDurationMs' => 0.0,
        'peakMemoryBytes' => 0,
    ];
    foreach ($workerMetrics as $metric) {
        foreach ($totals as $key => $_) {
            if ($key === 'peakMemoryBytes') {
                $totals[$key] = max($totals[$key], (int) ($metric[$key] ?? 0));
            } else {
                $totals[$key] += $metric[$key] ?? 0;
            }
        }
    }

    $report = is_file($jsonReport) ? json_decode((string) file_get_contents($jsonReport), true) : null;
    $results[] = [
        'strategy' => $strategy,
        'profile' => $profile,
        'workers' => $workers,
        'exitCode' => $exitCode,
        'wallMs' => round($wallMs, 3),
        'childCpuMs' => round($cpuMs, 3),
        'metrics' => $totals,
        'workerMetrics' => $workerMetrics,
        'runnerReport' => $report,
        'outputTail' => array_slice($lines, -20),
    ];
}

file_put_contents($out, json_encode([
    'schemaVersion' => 1,
    'environment' => [
        'php' => PHP_VERSION,
        'os' => php_uname(),
        'opcacheCli' => (bool) ini_get('opcache.enable_cli'),
        'xdebug' => extension_loaded('xdebug'),
        'dependencies' => lockedDependencies($root),
    ],
    'results' => $results,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

foreach ($results as $result) {
    printf(
        "%s: exit=%d wall=%.1fms worlds=%d seedSql=%d testSql=%d txSql=%d\n",
        $result['strategy'],
        $result['exitCode'],
        $result['wallMs'],
        $result['metrics']['worldBuildCount'],
        $result['metrics']['seedSqlCount'],
        $result['metrics']['testSqlCount'],
        $result['metrics']['transactionSqlCount'],
    );
}

function childCpuSeconds(): float
{
    $usage = getrusage(1); // RUSAGE_CHILDREN
    return (float) $usage['ru_utime.tv_sec'] + ((float) $usage['ru_utime.tv_usec'] / 1000000)
        + (float) $usage['ru_stime.tv_sec'] + ((float) $usage['ru_stime.tv_usec'] / 1000000);
}

/**
 * Exact dependency revisions relevant to reproducible evidence.
 * @return array<string,array{version:string,reference:string}>
 */
function lockedDependencies(string $root): array
{
    $lock = json_decode((string) file_get_contents($root . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $watched = [
        'carthage-software/mago' => true,
        'lekoala/kaly-db' => true,
        'lekoala/kaly-mago' => true,
        'lekoala/kaly-tests' => true,
    ];
    $dependencies = [];
    foreach (['packages', 'packages-dev'] as $section) {
        foreach ($lock[$section] ?? [] as $package) {
            $name = (string) ($package['name'] ?? '');
            if (!isset($watched[$name])) {
                continue;
            }
            $dependencies[$name] = [
                'version' => (string) ($package['version'] ?? 'unknown'),
                'reference' => (string) (($package['source']['reference'] ?? null) ?: 'unknown'),
            ];
        }
    }
    ksort($dependencies);
    return $dependencies;
}
