<?php

declare(strict_types=1);

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/runtime-shift-concurrency.json';
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || !is_array($artifact['cells'] ?? null)) {
    throw new RuntimeException('Invalid runtime-shift concurrency artifact');
}
$seen = [];
foreach ($artifact['cells'] as $cell) {
    if (!is_array($cell)) {
        throw new RuntimeException('Invalid concurrency cell');
    }
    $key = ($cell['runtime'] ?? '?') . '/' . ($cell['workers'] ?? '?') . '/' . ($cell['clientConcurrency'] ?? '?');
    $seen[$key] = $cell;
    if (($cell['throughputPerSecond'] ?? 0) <= 0 || ($cell['applicationErrorCount'] ?? 0) < 1) {
        throw new RuntimeException('Concurrency cell lacks traffic or application-error evidence: ' . $key);
    }
    if ((int) ($cell['workers'] ?? 0) === 1 && (int) ($cell['distinctWorkerBoots'] ?? 0) !== 1) {
        throw new RuntimeException('One-worker cell used several worker boots: ' . $key);
    }
}
foreach (['r4', 'r6'] as $runtime) {
    foreach ([1, 2] as $workers) {
        foreach ([1, 4] as $concurrency) {
            if (!isset($seen[$runtime . '/' . $workers . '/' . $concurrency])) {
                throw new RuntimeException('Missing concurrency cell ' . $runtime . '/' . $workers . '/' . $concurrency);
            }
        }
    }
    if ((int) ($seen[$runtime . '/2/4']['distinctWorkerBoots'] ?? 0) < 2) {
        throw new RuntimeException($runtime . ' did not distribute concurrent traffic across two workers');
    }
}
echo "runtime-shift concurrency assertions passed\n";
