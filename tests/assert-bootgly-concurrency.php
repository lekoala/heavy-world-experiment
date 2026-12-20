<?php

declare(strict_types=1);

$file = $argv[1] ?? null;
if (!is_string($file) || !is_file($file)) {
    fwrite(STDERR, "usage: php tests/assert-bootgly-concurrency.php <artifact.json>\n");
    exit(2);
}

$artifact = json_decode((string) file_get_contents($file), true);
if (!is_array($artifact)) {
    fwrite(STDERR, "invalid JSON artifact\n");
    exit(1);
}

$failures = [];
function bt(bool $condition, string $message, array &$failures): void
{
    if (!$condition) {
        $failures[] = $message;
    }
}

bt(($artifact['suite'] ?? null) === 'bootgly-concurrency', 'suite identity mismatch', $failures);
bt(($artifact['phase'] ?? null) === 'phase-c-server-shaped-concurrency', 'phase identity mismatch', $failures);
bt(version_compare((string) ($artifact['environment']['php'] ?? '0'), '8.6.0', '>='), 'artifact was not produced on PHP 8.6+', $failures);
bt(($artifact['environment']['bootgly']['version'] ?? null) === 'v1.5.3', 'Bootgly version is not the pinned v1.5.3', $failures);
bt(strlen((string) ($artifact['environment']['bootgly']['reference'] ?? '')) === 40, 'Bootgly source revision is missing', $failures);

$config = $artifact['configuration'] ?? [];
$sizes = is_array($config['sizes'] ?? null) ? $config['sizes'] : [];
$scenarios = is_array($config['scenarios'] ?? null) ? $config['scenarios'] : [];
$backends = is_array($config['backends'] ?? null) ? $config['backends'] : [];
$cycles = (int) ($config['cycles'] ?? 0);
$repetitions = (int) ($config['repetitions'] ?? 0);
$samples = is_array($artifact['samples'] ?? null) ? $artifact['samples'] : [];

bt($sizes !== [], 'missing sizes', $failures);
bt($scenarios === ['sparse-long', 'dense-long', 'sparse-churn'], 'scenario matrix mismatch', $failures);
bt($backends === ['select', 'poll'], 'backend matrix mismatch', $failures);
bt(($config['workers'] ?? null) === 1, 'worker count is not exactly one', $failures);
bt(($config['controlConnections'] ?? null) === 1, 'control connection count is not exactly one', $failures);
bt(count($samples) === count($sizes) * count($scenarios) * count($backends) * $repetitions, 'sample count does not match the exact matrix', $failures);

$expectedScenario = [
    'sparse-long' => [16, 64],
    'dense-long' => [1, 64],
    'sparse-churn' => [16, 1],
];
$seen = [];
foreach ($samples as $sample) {
    if (!is_array($sample)) {
        bt(false, 'non-object sample', $failures);
        continue;
    }
    $key = implode(':', [
        (string) ($sample['size'] ?? '?'),
        (string) ($sample['scenario'] ?? '?'),
        (string) ($sample['backend'] ?? '?'),
        (string) ($sample['repetition'] ?? '?'),
    ]);
    bt(!isset($seen[$key]), 'duplicate sample cell: ' . $key, $failures);
    $seen[$key] = true;

    $scenario = (string) ($sample['scenario'] ?? '');
    bt(isset($expectedScenario[$scenario]), 'unknown scenario in sample: ' . $scenario, $failures);
    if (isset($expectedScenario[$scenario])) {
        [$denominator, $lifetime] = $expectedScenario[$scenario];
        bt(($sample['activityDenominator'] ?? null) === $denominator, 'activity denominator mismatch: ' . $key, $failures);
        bt(($sample['lifetime'] ?? null) === $lifetime, 'lifetime mismatch: ' . $key, $failures);
    }

    bt(($sample['correct'] ?? false) === true, 'sample is not correct: ' . $key . ' — ' . (string) ($sample['failure']['message'] ?? 'no failure message'), $failures);
    bt(($sample['verification']['responsesMatch'] ?? false) === true, 'response count mismatch: ' . $key, $failures);
    bt(($sample['verification']['replacementsMatch'] ?? false) === true, 'replacement count mismatch: ' . $key, $failures);
    bt(($sample['verification']['expectedResponses'] ?? 0) === (($sample['activePerCycle'] ?? 0) * $cycles), 'expected response identity mismatch: ' . $key, $failures);
    bt(($sample['edgeValidation']['partialRequestOk'] ?? false) === true, 'partial-request validation failed: ' . $key, $failures);
    bt(($sample['edgeValidation']['abortSurvivedOk'] ?? false) === true, 'abort-survival validation failed: ' . $key, $failures);

    $identity = $sample['serverIdentity'] ?? [];
    if (($sample['backend'] ?? null) === 'select') {
        bt(($identity['loop'] ?? null) === 'Bootgly\\WPI\\Events\\Select', 'select backend identity mismatch: ' . $key, $failures);
    } else {
        bt(($identity['loop'] ?? null) === 'Bootgly\\WPI\\Events\\Poll', 'poll backend identity mismatch: ' . $key, $failures);
        bt(($identity['kernel'] ?? null) === 'Epoll', 'poll kernel is not Linux epoll: ' . $key, $failures);
    }
    bt((int) ($identity['workerPid'] ?? 0) !== (int) ($identity['rootPid'] ?? 0), 'server identity does not prove a separate worker process: ' . $key, $failures);

    foreach (['setup', 'idle', 'workload'] as $phase) {
        bt(array_key_exists($phase, $sample), 'missing phase measurements ' . $phase . ': ' . $key, $failures);
        if (isset($sample[$phase]['workerCpuRawMs'])) {
            bt($sample[$phase]['workerCpuRawMs'] >= 0, 'negative raw worker CPU in ' . $phase . ': ' . $key, $failures);
        }
    }
    bt(($sample['setup']['serverProcesses'] ?? 0) === 2, 'server tree is not master+one worker: ' . $key, $failures);
    bt(($sample['workload']['workerMemoryBytes'] ?? 0) > 0, 'missing worker memory measurement: ' . $key, $failures);
    bt(($sample['workload']['responseBytes'] ?? 0) > 0, 'missing response byte accounting: ' . $key, $failures);
    bt(($sample['control']['persistentConnection'] ?? false) === true, 'control connection is not persistent: ' . $key, $failures);
    bt(($sample['control']['calibratedAtClientCardinality'] ?? null) === ($sample['size'] ?? null), 'control probe was not calibrated at full client cardinality: ' . $key, $failures);
    bt(count($sample['control']['cpuCostSamplesMs'] ?? []) === 5, 'control calibration does not contain five samples: ' . $key, $failures);
}

foreach ($sizes as $size) {
    foreach ($scenarios as $scenario) {
        foreach ($backends as $backend) {
            for ($repetition = 0; $repetition < $repetitions; $repetition++) {
                $key = $size . ':' . $scenario . ':' . $backend . ':' . $repetition;
                bt(isset($seen[$key]), 'missing exact matrix sample: ' . $key, $failures);
            }
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, "bootgly-concurrency assertions failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "bootgly-concurrency assertions passed\n";
