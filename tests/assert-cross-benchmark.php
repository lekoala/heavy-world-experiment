<?php

declare(strict_types=1);

$file = $argv[1] ?? 'benchmarks/results/cross-process-http-matrix.json';
if (!is_file($file)) {
    fwrite(STDERR, "Benchmark artifact not found: {$file}\n");
    exit(1);
}
$decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($decoded)) {
    fwrite(STDERR, "Invalid benchmark artifact\n");
    exit(1);
}
$failures = [];
$cells = $decoded['cells'] ?? [];
if (!is_array($cells)) {
    fwrite(STDERR, "Benchmark artifact has no cells\n");
    exit(1);
}

foreach ($cells as $cell) {
    if (!is_array($cell)) {
        $failures[] = 'invalid cell payload';
        continue;
    }
    $strategy = stringValue($cell, 'strategy');
    $ratio = stringValue($cell, 'mutationRatio');
    $iteration = stringValue($cell, 'iteration');
    $label = $strategy . '/' . $ratio . '%/iteration-' . $iteration;
    if (($cell['failed'] ?? null) !== null) {
        $failures[] = $label . ' failed: ' . scalarString($cell['failed']);
        continue;
    }
    $scenarioCount = intValue($cell, 'scenarioCount');
    $mutatingCount = intValue($cell, 'mutatingCount');
    $metricsValue = $cell['metrics'] ?? [];
    if (!is_array($metricsValue)) {
        $failures[] = $label . ' has no metrics';
        continue;
    }
    $metrics = $metricsValue;
    $expectBuilds = $strategy === 'e1' ? $scenarioCount : 1;
    invariant($failures, $label, 'world builds', intValue($metrics, 'worldBuilds'), $expectBuilds);
    if ($strategy === 'e2' || $strategy === 'e3') {
        invariant($failures, $label, 'restorations', intValue($metrics, 'restorations'), $scenarioCount);
    }
    if ($strategy === 'e4') {
        // Mutating scenarios run first. Except for the all-mutating cell, the final
        // mutation is followed by a read scenario that pays for restoration.
        $expectedRestorations = max(0, $mutatingCount - ($mutatingCount === $scenarioCount ? 1 : 0));
        invariant($failures, $label, 'restorations', intValue($metrics, 'restorations'), $expectedRestorations);
        invariant($failures, $label, 'skipped restorations', intValue($metrics, 'skippedRestorations'), $scenarioCount - $expectedRestorations);
    }
    if ($strategy === 'e5') {
        invariant($failures, $label, 'restorations', intValue($metrics, 'restorations'), 0);
    }
    $requestsPerMutation = array_key_exists('browserStartupMs', $cell) ? 2 : 1;
    if (intValue($metrics, 'httpRequests') !== $scenarioCount * 3 + $mutatingCount * $requestsPerMutation) {
        $failures[] = $label . ' unexpected HTTP request count: ' . intValue($metrics, 'httpRequests');
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL  {$failure}\n");
    }
    exit(1);
}

echo 'Cross-process benchmark structural assertions passed' . "\n";

/** @param array<array-key,mixed> $data */
function intValue(array $data, string $key): int
{
    $value = $data[$key] ?? null;
    if (!is_numeric($value)) {
        throw new RuntimeException('Missing numeric benchmark value: ' . $key);
    }
    return (int) $value;
}

/** @param array<array-key,mixed> $data */
function stringValue(array $data, string $key): string
{
    return scalarString($data[$key] ?? '');
}

function scalarString(mixed $value): string
{
    if (is_scalar($value)) {
        return (string) $value;
    }
    return 'invalid';
}

function invariant(array &$failures, string $label, string $name, int $actual, int $expected): void
{
    if ($actual !== $expected) {
        $failures[] = $label . ' ' . $name . ': expected ' . $expected . ', got ' . $actual;
    }
}
