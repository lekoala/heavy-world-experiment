<?php

declare(strict_types=1);

/**
 * Structural assertions for the di-resolution-cost artifact (fresh-process
 * edition). Contracts are behavioral and count-based: graph correctness,
 * exact instantiation counts, laziness of unused declarations, shared-instance
 * identity, reuse without new instantiations. No timing thresholds.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/di-resolution-cost.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || ($artifact['suite'] ?? null) !== 'di-resolution-cost') {
    fwrite(STDERR, 'invalid di-resolution-cost artifact' . PHP_EOL);
    exit(1);
}
$failures = [];

function dc(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$cint = static function (mixed $value): int {
    return is_numeric($value) ? (int) $value : -1;
};

$variants = ['d0manual', 'd1kaly', 'd1kalyProd', 'd2phpdi', 'd3phpdiCompiled', 'd4symfonyCompiled'];
$mirror = ['m1mirrorMemo', 'm2mirrorRaw'];
$cellList = $artifact['cells'] ?? [];
dc(is_array($cellList) && count($cellList) >= 6, 'matrix-has-cells', $failures);

foreach (is_array($cellList) ? $cellList : [] as $cell) {
    if (!is_array($cell) || !isset($cell['shape'], $cell['size'])) {
        continue;
    }
    $size = $cint($cell['size']);
    $label = (string) $cell['shape'] . '-' . $size;
    foreach (array_merge($variants, $mirror) as $variant) {
        $data = $cell['variants'][$variant] ?? null;
        dc(is_array($data), "$label-$variant-present", $failures);
        if (!is_array($data)) {
            continue;
        }
        dc(!empty($data['correct']), "$label-$variant-correct", $failures);
    }
    foreach ($variants as $variant) {
        $data = $cell['variants'][$variant] ?? [];
        if (!is_array($data)) {
            continue;
        }
        // Exactly one instantiation per reachable service, and the object
        // graph holds exactly that many distinct instances: sharing is
        // structural identity, not a constructor count coincidence.
        dc($cint($data['instantiations'] ?? null) === $size, "$label-$variant-exactly-n-instantiations", $failures);
        dc($cint($data['distinctInstances'] ?? null) === $size, "$label-$variant-distinct-instances-match", $failures);
        // Reuse is structural: same instance returned, zero new constructions.
        if ($variant !== 'd0manual') {
            dc(!empty($data['reuseSameInstance']), "$label-$variant-reuse-same-instance", $failures);
            dc($cint($data['reuseNewInstantiations'] ?? null) === 0, "$label-$variant-reuse-no-new-instantiations", $failures);
        }
    }
    // Mirror lens: memoized reflection reflects once per class per process,
    // unmemoized once per class per container cycle.
    $m1 = $cell['variants']['m1mirrorMemo'] ?? [];
    $m2 = $cell['variants']['m2mirrorRaw'] ?? [];
    if (is_array($m1) && isset($m1['reflectionPerCycle']) && is_array($m1['reflectionPerCycle'])) {
        dc(($m1['reflectionPerCycle'][0] ?? null) === $size, "$label-m1-reflects-once-per-class-first-cycle", $failures);
        dc(($m1['reflectionPerCycle'][1] ?? null) === 0, "$label-m1-no-reflection-second-cycle", $failures);
    }
    if (is_array($m2) && isset($m2['reflectionPerCycle']) && is_array($m2['reflectionPerCycle'])) {
        dc(($m2['reflectionPerCycle'][0] ?? null) === $size, "$label-m2-reflects-first-cycle", $failures);
        dc(($m2['reflectionPerCycle'][1] ?? null) === $size, "$label-m2-reflects-every-cycle", $failures);
    }
    // Compiled variants produce artifacts.
    $compilation = $cell['compilation'] ?? [];
    if (is_array($compilation)) {
        dc(($compilation['phpdi']['bytes'] ?? 0) > 0, "$label-phpdi-compiled-artifact", $failures);
        dc(($compilation['symfony']['bytes'] ?? 0) > 0, "$label-symfony-compiled-artifact", $failures);
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . PHP_EOL);
    }
    exit(1);
}
echo 'di-resolution-cost assertions passed' . PHP_EOL;
