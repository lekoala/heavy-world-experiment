<?php

declare(strict_types=1);

/**
 * Structural assertions for the di-resolution-cost artifact. Contracts are
 * behavioral and count-based: correctness of the resolved graph, exact
 * instantiation counts, laziness of unused declarations, cheap reuse. No
 * timing thresholds — compilation break-even analysis belongs in the report.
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
$cfloat = static function (mixed $value): float {
    return is_numeric($value) ? (float) $value : -1.0;
};

$variants = ['d0manual', 'd1kaly', 'd2phpdi', 'd3phpdiCompiled', 'd4symfonyCompiled'];
$cellList = $artifact['cells'] ?? [];
dc(is_array($cellList) && count($cellList) >= 6, 'matrix-has-cells', $failures);

foreach (is_array($cellList) ? $cellList : [] as $cell) {
    if (!is_array($cell) || !isset($cell['shape'], $cell['size'])) {
        continue;
    }
    $size = $cint($cell['size']);
    $label = (string) $cell['shape'] . '-' . $size;
    foreach ($variants as $variant) {
        $data = $cell['variants'][$variant] ?? null;
        dc(is_array($data), "$label-$variant-present", $failures);
        if (!is_array($data)) {
            continue;
        }
        // Correctness: the resolved graph is complete and shared — exactly one
        // instantiation per reachable service, whatever the container.
        dc(!empty($data['correct']), "$label-$variant-correct", $failures);
        dc($cint($data['instantiationsPerCycle'] ?? null) === $size, "$label-$variant-exactly-n-instantiations", $failures);
        // Laziness: declared-but-unused services are never instantiated —
        // the instantiation count would otherwise exceed the used graph size.
        // (Contractually implied by the exact count above; stated separately
        // because it is the property real applications depend on.)
        // Reuse must be cheaper than first resolution by orders of magnitude:
        // shared instances are a lookup, not a rebuild. Structural fact, but
        // verified through a loose timing ratio bound — the only timing-adjacent
        // contract, chosen wide enough to be platform-independent.
        $cycle = $cfloat($data['cycleMedianMs'] ?? null);
        $reuse = $cfloat($data['reuseMedianMs'] ?? null);
        if ($cycle > 0 && $reuse >= 0) {
            dc($reuse < $cycle / 2, "$label-$variant-reuse-is-lookup", $failures);
        }
    }
    // Compiled variants must produce an artifact and report its size.
    foreach (['d3phpdiCompiled', 'd4symfonyCompiled'] as $variant) {
        $data = $cell['variants'][$variant] ?? null;
        if (is_array($data)) {
            dc($cint($data['compiledBytes'] ?? null) > 0, "$label-$variant-compiled-artifact", $failures);
            dc($cfloat($data['upfrontMs'] ?? null) > 0, "$label-$variant-upfront-measured", $failures);
        }
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . PHP_EOL);
    }
    exit(1);
}
echo 'di-resolution-cost assertions passed' . PHP_EOL;
