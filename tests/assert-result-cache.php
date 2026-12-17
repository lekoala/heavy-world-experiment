<?php

declare(strict_types=1);

/**
 * Structural contracts for the result-cache (C5) artifact — cross-process
 * edition. Timings are never asserted; correctness outcomes, staleness
 * evidence, invalidation accounting and execution counts are.
 *
 * Usage: php tests/assert-result-cache.php [result-cache-cost.json]
 */

$root = dirname(__DIR__);
$path = $argv[1] ?? $root . '/benchmarks/results/result-cache-cost.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}

$decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$artifact = is_array($decoded) ? $decoded : [];
$failures = [];

function rc(string $name, bool $condition, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$rint = static function (mixed $value): int {
    return is_numeric($value) ? (int) $value : -1;
};

$cells = is_array($artifact['cells'] ?? null) ? $artifact['cells'] : [];
rc('matrix-has-cells', count($cells) >= 6, $failures);
$products = $rint($artifact['products'] ?? null);
$requests = $rint($artifact['requestsPerRun'] ?? null);
rc('dimensions-present', $products > 0 && $requests > 0, $failures);
rc('cross-process-model-documented', is_string($artifact['model'] ?? null) && str_contains((string) $artifact['model'], 'child process'), $failures);

$byKey = [];
$rates = [];
foreach ($cells as $cell) {
    if (is_array($cell) && isset($cell['variant'], $cell['mutationRate'])) {
        $byKey[$cell['variant'] . '@' . $cell['mutationRate']] = $cell;
        $rates[$rint($cell['mutationRate'])] = true;
    }
}
$rates = array_keys($rates);

// Each run renders products+1 fragments per executed request (cards + sidebar).
$perRequestFragments = $products + 1;

foreach ($rates as $rate) {
    foreach (['r0naive', 'r1optimized', 'r2fragmentCache', 'r4pageCache'] as $variant) {
        $cell = $byKey["$variant@$rate"] ?? null;
        if (!is_array($cell)) {
            rc("$variant@$rate present", false, $failures);
            continue;
        }
        rc("$variant@$rate correct every request", ($cell['correctEveryRequest'] ?? null) === true, $failures);
    }
    // Uncached references execute every fragment of every request.
    foreach (['r0naive', 'r1optimized'] as $variant) {
        $cell = $byKey["$variant@$rate"];
        $counters = is_array($cell['counters'] ?? null) ? $cell['counters'] : [];
        rc("$variant@$rate executes all fragments", $rint($counters['fragmentExecutions'] ?? null) === $perRequestFragments * $requests, $failures);
    }
    $r2 = $byKey["r2fragmentCache@$rate"];
    $c2 = is_array($r2['counters'] ?? null) ? $r2['counters'] : [];
    if ($rate === 0) {
        // At zero mutation: one full execution — first request — then pure hits.
        rc('r2@0 fragments executed once', $rint($c2['fragmentExecutions'] ?? null) === $perRequestFragments, $failures);
        rc('r2@0 cross-process hits occur', $rint($c2['cacheHits'] ?? null) > 0, $failures);
    } else {
        rc("r2@$rate invalidations occur", $rint($c2['invalidations'] ?? null) > 0, $failures);
        rc("r2@$rate entries invalidated counted", $rint($c2['entriesInvalidated'] ?? null) > 0, $failures);
        rc("r2@$rate re-execution above floor", $rint($c2['fragmentExecutions'] ?? null) > $perRequestFragments, $failures);
    }
    // Negative control: mandatory — its absence is a gate failure, because
    // without it nothing proves the correctness scenarios exercise staleness.
    $r3 = $byKey["r3noInvalidation@$rate"] ?? null;
    if (!is_array($r3)) {
        rc("r3@$rate negative control present", false, $failures);
    } else {
        if ($rate === 0) {
            rc('r3@0 correct without mutations', ($r3['correctEveryRequest'] ?? null) === true, $failures);
        } else {
            rc("r3@$rate stale observed", ($r3['staleObserved'] ?? null) === true, $failures);
            rc("r3@$rate incorrect as expected", ($r3['correctEveryRequest'] ?? null) === false, $failures);
        }
    }
    // Page cache: SQL elimination is the page-level prize. At zero mutation
    // only the first request touches the database at all.
    $r4 = $byKey["r4pageCache@$rate"];
    $c4 = is_array($r4['counters'] ?? null) ? $r4['counters'] : [];
    if ($rate === 0) {
        rc('r4@0 single page execution', $rint($c4['fragmentExecutions'] ?? null) === $perRequestFragments, $failures);
        rc('r4@0 sql eliminated after first request', $rint($c4['sqlQueries'] ?? null) === 2, $failures);
    } else {
        rc("r4@$rate coarse invalidation cost", $rint($c4['fragmentExecutions'] ?? null) === $perRequestFragments * $requests, $failures);
    }
    // Fragment cache reality at zero mutation: content queries are eliminated
    // on hits, but the manifest query is never eliminated — SQL drops below
    // the uncached reference yet stays strictly above the page cache's near
    // total elimination. The measured boundary of fragment caching, contracted.
    if ($rate === 0) {
        $r1c = is_array($byKey["r1optimized@$rate"]['counters'] ?? null) ? $byKey["r1optimized@$rate"]['counters'] : [];
        rc('r2@0 sql below uncached', $rint($c2['sqlQueries'] ?? null) < $rint($r1c['sqlQueries'] ?? -1), $failures);
        rc('r2@0 sql above page-cache floor', $rint($c2['sqlQueries'] ?? null) > $rint($c4['sqlQueries'] ?? PHP_INT_MAX), $failures);
    }
}

if ($failures !== []) {
    fwrite(STDERR, "result-cache contract failures:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "result-cache contracts hold\n";
