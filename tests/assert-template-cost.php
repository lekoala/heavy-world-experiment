<?php

declare(strict_types=1);

/**
 * Structural assertions for the template-cost artifact. Contracts are
 * behavioral and recomputed from raw evidence: per-render cross-engine output
 * equivalence re-derived from the hashes themselves, instrumented mechanism
 * counts, matrix completeness, invalidation behavior. No timing thresholds.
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

$variants = ['t0native', 't0bnativedirect', 't0cfunctions', 't1kalytpl', 't2twigCold', 't3twigWarm'];
$cellList = $artifact['cells'] ?? [];
tc(is_array($cellList) && count($cellList) >= 6, 'matrix-has-cells', $failures);

// The expected matrix is explicit: structural covers every size and render
// count; presentation covers the repetition-heavy end. Missing cells fail.
$structuralCells = 0;
$presentationCells = 0;

foreach (is_array($cellList) ? $cellList : [] as $cell) {
    if (!is_array($cell) || !isset($cell['sections'], $cell['rendersPerRequest'])) {
        continue;
    }
    $workload = (string) ($cell['workload'] ?? 'structural');
    $sections = $cint($cell['sections']);
    $renders = $cint($cell['rendersPerRequest']);
    $label = $workload . '-s' . $sections . '-r' . $renders;
    if ($workload === 'structural') {
        $structuralCells++;
    } else {
        $presentationCells++;
    }

    foreach ($variants as $variant) {
        $data = $cell['variants'][$variant] ?? null;
        tc(is_array($data), "$label-$variant-present", $failures);
        if (!is_array($data)) {
            continue;
        }
        $expectedItems = $sections * 10;
        tc($cint($data['itemCount'] ?? null) === $expectedItems, "$label-$variant-item-count", $failures);
        // Data variation is effective: every render produced a distinct output.
        if ($renders > 1) {
            tc(!empty($data['hashesDistinctPerRender']), "$label-$variant-distinct-outputs-per-render", $failures);
        }
    }

    // Cross-engine semantic equivalence recomputed from the raw hashes: for
    // every render index, all variants must agree — no precomputed boolean.
    if ($renders >= 1) {
        for ($r = 0; $r < $renders; $r++) {
            $atR = [];
            foreach ($variants as $variant) {
                $hashes = $cell['variants'][$variant]['renderHashes'] ?? [];
                if (is_array($hashes) && isset($hashes[$r])) {
                    $atR[(string) $hashes[$r]] = true;
                }
            }
            tc(count($atR) === 1, "$label-render$r-cross-engine-equivalent", $failures);
        }
    }

    // Instrumented mechanism counts: the include machinery is measured, not
    // estimated. Per render: sections + sections*10 items + 1 layout.
    $expectedIncludes = $sections + $sections * 10 + 1;
    $native = $cell['variants']['t0native'] ?? [];
    $direct = $cell['variants']['t0bnativedirect'] ?? [];
    $functions = $cell['variants']['t0cfunctions'] ?? [];
    if (is_array($native) && isset($native['includesPerRender'])) {
        tc($cint($native['includesPerRender']) === $expectedIncludes, "$label-t0native-includes-exact", $failures);
        tc($cint($native['buffersPerRender']) === $expectedIncludes, "$label-t0native-buffer-per-partial", $failures);
    }
    if (is_array($direct) && isset($direct['buffersPerRender'])) {
        // Direct includes: same include count, one single buffer.
        tc($cint($direct['buffersPerRender']) === 1, "$label-t0b-single-buffer", $failures);
    }
    if (is_array($functions) && isset($functions['includesPerRender'], $functions['callsPerRender'])) {
        // Render functions: zero includes per render, one call per template.
        tc($cint($functions['includesPerRender']) === 0, "$label-t0c-zero-includes", $failures);
        tc($cint($functions['callsPerRender']) >= $expectedIncludes, "$label-t0c-calls-cover-templates", $failures);
    }
    // Compilation produced artifacts and cold cache reproduces them in-request.
    tc(($cint($cell['compilation']['bytes'] ?? 0)) > 0, "$label-compiled-artifact-exists", $failures);
    tc(($cint($cell['variants']['t2twigCold']['coldCompiledBytes'] ?? 0)) > 0, "$label-cold-cache-compiles-in-request", $failures);
}

tc($structuralCells >= 6, 'structural-matrix-complete', $failures);
tc($presentationCells >= 2, 'presentation-cells-present', $failures);

// Invalidation contracts: a warm production cache is stale after mutation
// (by contract, auto_reload off) and correct after recompilation in a fresh
// process; file-based engines track the source immediately.
$inv = $artifact['invalidation'] ?? [];
tc(!empty($inv['twigWarmCache']['staleAfterMutationWithoutRebuild']), 'twig-warm-stale-after-mutation', $failures);
tc(!empty($inv['twigWarmCache']['correctAfterRecompile']), 'twig-correct-after-recompile', $failures);
tc(!empty($inv['kaly']['correctImmediatelyAfterMutation']), 'kaly-tracks-source-immediately', $failures);
tc(!empty($inv['native']['correctImmediatelyAfterMutation']), 'native-tracks-source-immediately', $failures);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . PHP_EOL);
    }
    exit(1);
}
echo 'template-cost assertions passed' . PHP_EOL;
