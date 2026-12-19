<?php

declare(strict_types=1);

use HeavyWorld\ObservationTax\LoopObservationState;
use HeavyWorld\ObservationTax\ObservedLoop;
use HeavyWorld\ObservationTax\ObservedRepresentationReader;
use HeavyWorld\ObservationTax\SqlObservationState;
use HeavyWorld\RepresentationTax\RepresentationCanonical;

require dirname(__DIR__) . '/vendor/autoload.php';

$processStarted = hrtime(true);
$options = getopt('', ['kind:', 'workload:', 'observer:', 'schema::', 'export::', 'iterations::']);
$kind = (string) ($options['kind'] ?? '');
$workload = (string) ($options['workload'] ?? '');
$observerName = (string) ($options['observer'] ?? '');
$schema = (string) ($options['schema'] ?? '');
$exportEvents = ((string) ($options['export'] ?? '0')) === '1';
$iterations = max(1, (int) ($options['iterations'] ?? 20000));

if (!in_array($kind, ['sql', 'loop'], true) || !in_array($observerName, ['o0', 'o1', 'o2', 'o3', 'o4'], true)) {
    fwrite(STDERR, "usage: observation-tax-worker.php --kind=sql|loop --workload=NAME --observer=o0..o4 [--schema=NAME] [--export=1] [--iterations=N]\n");
    exit(2);
}

/** @return array<string,int> */
function observationMemorySnapshot(): array
{
    $rss = 0;
    $statm = is_file('/proc/self/statm') ? file_get_contents('/proc/self/statm') : false;
    if (is_string($statm)) {
        $parts = explode(' ', trim($statm));
        $rss = ((int) ($parts[1] ?? 0)) * 4096;
    }
    return [
        'usedBytes' => memory_get_usage(false),
        'allocatedBytes' => memory_get_usage(true),
        'peakBytes' => memory_get_peak_usage(false),
        'rssBytes' => $rss,
    ];
}

function observationCpuMicros(): int
{
    $usage = getrusage();
    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
        + intdiv($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'], 1);
}

$sqlObservation = null;
$loopObservation = null;
$payload = null;
$canonical = null;
$items = null;
$pdo = null;

if ($kind === 'sql') {
    if ($schema === '' || !preg_match('/^[a-z0-9_]+$/', $schema)) {
        fwrite(STDERR, "sql workers require a safe schema name\n");
        exit(2);
    }
    $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
    $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
    $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('SET search_path TO ' . $schema);

    // Warm database buffers and driver metadata outside the measured section.
    $warmObserver = new SqlObservationState('o0');
    $warm = ObservedRepresentationReader::read($pdo, 'grouped-reference', $warmObserver);
    unset($warm, $warmObserver);
    gc_collect_cycles();
    $sqlObservation = new SqlObservationState($observerName);
} else {
    $items = ObservedLoop::items($iterations);
    $loopObservation = new LoopObservationState($observerName);
}

$setupMs = ((float) hrtime(true) - $processStarted) / 1e6;
if (function_exists('memory_reset_peak_usage')) {
    memory_reset_peak_usage();
}
$memoryBefore = observationMemorySnapshot();
$cpuBefore = observationCpuMicros();
$started = hrtime(true);

if ($kind === 'sql') {
    if ($pdo === null || !$sqlObservation instanceof SqlObservationState) {
        throw new RuntimeException('SQL observation worker is not initialized');
    }
    $payload = ObservedRepresentationReader::read($pdo, $workload, $sqlObservation);
    $canonical = RepresentationCanonical::digest($payload);
} else {
    if (!is_array($items) || !$loopObservation instanceof LoopObservationState) {
        throw new RuntimeException('Loop observation worker is not initialized');
    }
    $canonical = ObservedLoop::checksum($items, $workload, $loopObservation);
}

$workloadWallMs = ((float) hrtime(true) - $started) / 1e6;
$cpuMs = (observationCpuMicros() - $cpuBefore) / 1000;
$memoryAfterRead = observationMemorySnapshot();

$observation = [];
$eventExport = null;
$aggregateExport = null;
if ($sqlObservation instanceof SqlObservationState) {
    $observation = $sqlObservation->export();
} elseif ($loopObservation instanceof LoopObservationState) {
    $observation = $loopObservation->export();
}
if ($observerName !== 'o0' && $observerName !== 'o1') {
    $exportStarted = hrtime(true);
    $aggregateJson = json_encode($observation, JSON_THROW_ON_ERROR);
    $aggregateExport = [
        'jsonBytes' => strlen($aggregateJson),
        'exportMs' => round(((float) hrtime(true) - $exportStarted) / 1e6, 3),
    ];
}
if ($observerName === 'o4' && $exportEvents) {
    if ($sqlObservation instanceof SqlObservationState) {
        $eventExport = $sqlObservation->exportEvents();
    } elseif ($loopObservation instanceof LoopObservationState) {
        $eventExport = $loopObservation->exportEvents();
    }
}

unset($payload);
if ($sqlObservation instanceof SqlObservationState) {
    $sqlObservation->events = [];
}
if ($loopObservation instanceof LoopObservationState) {
    $loopObservation->events = [];
}
gc_collect_cycles();
$memoryAfterRelease = observationMemorySnapshot();
unset($items);

echo json_encode([
    'kind' => $kind,
    'workload' => $workload,
    'observer' => $observerName,
    'exportEvents' => $exportEvents,
    'canonical' => $canonical,
    'setupMs' => round($setupMs, 3),
    'workloadWallMs' => round($workloadWallMs, 3),
    'cpuMs' => round($cpuMs, 3),
    'processSelfMs' => round(((float) hrtime(true) - $processStarted) / 1e6, 3),
    'memory' => [
        'before' => $memoryBefore,
        'afterRead' => $memoryAfterRead,
        'afterRelease' => $memoryAfterRelease,
    ],
    'observation' => $observation,
    'aggregateExport' => $aggregateExport,
    'eventExport' => $eventExport,
], JSON_THROW_ON_ERROR);
