<?php

declare(strict_types=1);

/**
 * Structural assertions for the template-cost artifact. Contracts are
 * behavioral: semantic output equivalence across engines, full item counts,
 * compiled artifact existence and cold-cache reproduction. No timing
 * thresholds — cost relationships are report content, not CI contracts.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/template-cost.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || ($artifact['suite'] ?? null) !== 'template-cost') {
    fwrite(STDERR, 'invalid template-cost artifact' . PHP_EOL);
    exit(1);
}
$failures = [];

function tc(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$cint = static function (mixed $value): int {
    return is_numeric($value) ? (int) $value : -1;
};

$variants = ['t0native', 't1kalytpl', 't2twigCold', 't3twigWarm'];
$cellList = $artifact['cells'] ?? [];
tc(is_array($cellList) && count($cellList) >= 2, 'matrix-has-cells', $failures);

foreach (is_array($cellList) ? $cellList : [] as $cell) {
    if (!is_array($cell) || !isset($cell['sections'], $cell['rendersPerRequest'])) {
        continue;
    }
    $label = 's' . $cint($cell['sections']) . '-r' . $cint($cell['rendersPerRequest']);
    foreach ($variants as $variant) {
        $data = $cell['variants'][$variant] ?? null;
        tc(is_array($data), "$label-$variant-present", $failures);
        if (!is_array($data)) {
            continue;
        }
        // Every item of every section is rendered exactly once per render.
        $expectedItems = $cint($cell['sections']) * 10;
        tc($cint($data['itemCount'] ?? null) === $expectedItems, "$label-$variant-item-count", $failures);
        tc(($cint($data['outputBytes'] ?? 0)) > 0, "$label-$variant-output-nonempty", $failures);
    }
    // The central correctness contract: the four strategies produce the same
    // semantic output for the same data.
    tc(!empty($cell['outputEquivalent']), "$label-cross-engine-output-equivalent", $failures);
    tc(!empty($cell['itemCountCorrect']), "$label-item-count-correct", $failures);
    // Compilation produced artifacts and the cold variant reproduces them
    // in-process when the cache is empty.
    tc(($cint($cell['compilation']['bytes'] ?? 0)) > 0, "$label-compiled-artifact-exists", $failures);
    tc(($cint($cell['variants']['t2twigCold']['coldCompiledBytes'] ?? 0)) > 0, "$label-cold-cache-compiles-in-request", $failures);
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . PHP_EOL);
    }
    exit(1);
}
echo 'template-cost assertions passed' . PHP_EOL;
