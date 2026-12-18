<?php

declare(strict_types=1);

$file = $argv[1] ?? 'benchmarks/results/runtime-shift-longevity.json';
$data = json_decode((string) file_get_contents($file), true);
if (!is_array($data) || ($data['suite'] ?? null) !== 'runtime-shift-matrix') {
    throw new RuntimeException('Invalid runtime-shift longevity artifact');
}
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$cells = [];
$cellList = $data['cells'] ?? [];
if (!is_array($cellList)) {
    throw new RuntimeException('Invalid longevity cell list');
}
foreach ($cellList as $cell) {
    if (is_array($cell) && is_string($cell['runtime'] ?? null)) {
        $cells[$cell['runtime']] = $cell;
    }
}
$requests = (int) ($cells['r4']['requestCount'] ?? 0);
$assert(in_array($requests, [100, 1000, 10000], true), 'unexpected longevity series length');
foreach (['r4', 'r6'] as $runtime) {
    $cell = $cells[$runtime] ?? null;
    $assert(is_array($cell), $runtime . ' missing');
    $assert((int) ($cell['structuralSums']['resetFailures'] ?? 1) === 0, $runtime . ' had reset failures');
    $assert(isset($cell['workerRestartCount']) && is_int($cell['workerRestartCount']), $runtime . ' lacks recycle-count evidence');
    $assert(count($cell['workerBootIds'] ?? []) >= 1, $runtime . ' lacks worker boot identity evidence');
    $assert(count($cell['applicationIds']) >= 1, $runtime . ' lacks application identity evidence');
    $assert((int) ($cell['structuralSums']['resets'] ?? 0) === $requests, $runtime . ' did not reset once per request');
    $assert(isset($cell['processMemory']['growthAfterWarmupBytes'], $cell['processCpuJiffies'], $cell['steadyState']['p99Ms']), $runtime . ' lacks memory/cpu/dispersion evidence');
    $assert((int) ($cell['applicationErrorCount'] ?? 0) > 0, $runtime . ' did not exercise application errors');
}
echo "runtime-shift longevity assertions passed\n";
