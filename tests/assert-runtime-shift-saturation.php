<?php

declare(strict_types=1);

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/runtime-shift-saturation.json';
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (
    !is_array($artifact)
    || ($artifact['suite'] ?? null) !== 'runtime-shift-saturation'
    || !is_array($artifact['cells'] ?? null)
) {
    throw new RuntimeException('Invalid runtime-shift saturation artifact');
}
$concurrencies = $artifact['parameters']['concurrencies'] ?? [];
$workloads = $artifact['parameters']['workloads'] ?? [];
if (!is_array($concurrencies) || !is_array($workloads) || $concurrencies === [] || $workloads === []) {
    throw new RuntimeException('Saturation artifact lacks parameter evidence');
}
if (($artifact['parameters']['stateCountsOff'] ?? false) !== true) {
    throw new RuntimeException('Saturation artifact must keep W3 cardinality counts outside the measured request');
}

$seen = [];
foreach ($artifact['cells'] as $cell) {
    if (!is_array($cell)) {
        throw new RuntimeException('Invalid saturation cell');
    }
    $key = implode('/', [
        $cell['runtime'] ?? '?',
        $cell['workload'] ?? '?',
        $cell['clientConcurrency'] ?? '?',
        $cell['repetition'] ?? '?',
    ]);
    $seen[$key] = $cell;
    foreach (['completedRequests', 'successfulRequests', 'throughputPerSecond'] as $field) {
        if (($cell[$field] ?? 0) <= 0) {
            throw new RuntimeException('Saturation cell lacks completed traffic: ' . $key);
        }
    }
    if (
        !isset($cell['latency']['samplesMs'])
        || !is_array($cell['latency']['samplesMs'])
        || $cell['latency']['samplesMs'] === []
    ) {
        throw new RuntimeException('Saturation cell lacks raw latency samples: ' . $key);
    }
    if (
        !isset($cell['processResources']['cpuJiffiesObserved'], $cell['clientLoadGenerator']['cpuUtilizationPercent'])
    ) {
        throw new RuntimeException('Saturation cell lacks resource evidence: ' . $key);
    }
    if (($cell['errors']['transport'] ?? 1) !== 0 || ($cell['errors']['application'] ?? 1) !== 0) {
        throw new RuntimeException('Saturation cell contains transport or application errors: ' . $key);
    }
    if (($cell['successfulRequests'] ?? 0) !== ($cell['completedRequests'] ?? -1)) {
        throw new RuntimeException('Saturation cell did not complete every request successfully: ' . $key);
    }
    if (($cell['errors']['invalidJsonInSamples'] ?? 1) !== 0) {
        throw new RuntimeException('Sampled saturation responses were not valid JSON: ' . $key);
    }
    if (($cell['fixtureVerification']['matchesSuccessfulWrites'] ?? false) !== true) {
        throw new RuntimeException('Saturation fixture rows do not match successful writes: ' . $key);
    }

    $identity = $cell['workerIdentity'] ?? [];
    $runtime = (string) ($cell['runtime'] ?? '');
    if (
        ($runtime === 'r3' || $runtime === 'r4' || $runtime === 'r6')
        && (int) ($identity['distinctWorkerBootsInJsonSamples'] ?? 0) !== 1
    ) {
        throw new RuntimeException('Persistent-worker runtime unexpectedly changed worker boot identity: ' . $key);
    }
    if (
        $runtime === 'r3'
        && (int) ($identity['distinctApplicationIdsInJsonSamples'] ?? 0) < min(2, (int) $cell['completedRequests'])
    ) {
        throw new RuntimeException('Rebuilt FrankenPHP cell lacks application rebuild evidence: ' . $key);
    }
    if (
        ($runtime === 'r4' || $runtime === 'r6')
        && (int) ($identity['distinctApplicationIdsInJsonSamples'] ?? 0) !== 1
    ) {
        throw new RuntimeException('Persistent runtime did not retain one application identity: ' . $key);
    }
    if (
        $runtime === 'r5'
        && (int) ($identity['distinctWorkerBootsInJsonSamples'] ?? 0) < min(2, (int) $cell['completedRequests'])
    ) {
        throw new RuntimeException('RoadRunner rebuilt cell lacks worker replacement evidence: ' . $key);
    }
}

$repetitions = max(1, (int) ($artifact['parameters']['repetitions'] ?? 1));
$expectedCellCount = 4 * count($workloads) * count($concurrencies) * $repetitions;
if (count($artifact['cells']) !== $expectedCellCount) {
    throw new RuntimeException(
        'Saturation artifact does not contain the complete runtime/workload/concurrency/repetition matrix',
    );
}
foreach (['r3', 'r4', 'r5', 'r6'] as $runtime) {
    foreach ($workloads as $workload) {
        foreach ($concurrencies as $concurrency) {
            for ($repetition = 1; $repetition <= $repetitions; $repetition++) {
                $key = $runtime . '/' . $workload . '/' . $concurrency . '/' . $repetition;
                if (!isset($seen[$key])) {
                    throw new RuntimeException('Missing saturation cell ' . $key);
                }
            }
        }
    }
}

$comparisons = $artifact['withinFamilyComparisons'] ?? [];
if (!is_array($comparisons) || count($comparisons) !== (2 * count($workloads) * count($concurrencies))) {
    throw new RuntimeException('Saturation artifact lacks complete within-family comparisons');
}
foreach ($comparisons as $comparison) {
    if (($comparison['persistentToRebuiltThroughputRatio'] ?? 0) <= 0) {
        throw new RuntimeException('Invalid throughput ratio in saturation comparison');
    }
}

echo "runtime-shift saturation assertions passed\n";
