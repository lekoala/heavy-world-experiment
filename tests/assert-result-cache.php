<?php

declare(strict_types=1);

/**
 * Structural contracts for the result-cache (C5) artifact. Timings are never
 * asserted; correctness outcomes, staleness evidence, invalidation accounting
 * and execution counts are.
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

$byKey = [];
foreach ($cells as $cell) {
    if (is_array($cell) && isset($cell['variant'], $cell['mutationRate'])) {
        $byKey[$cell['variant'] . '@' . $cell['mutationRate']] = $cell;
    }
}

$rates = [];
foreach ($cells as $cell) {
    if (is_array($cell)) {
        $rates[$rint($cell['mutationRate'] ?? null)] = true;
    }
}
$rates = array_keys($rates);

foreach ($rates as $rate) {
    foreach (['r0naive', 'r1optimized', 'r2fragmentCache', 'r4pageCache'] as $variant) {
        $cell = $byKey["$variant@$rate"] ?? null;
        if (!is_array($cell)) {
            rc("$variant@$rate present", false, $failures);
            continue;
        }
        rc("$variant@$rate correct every request", ($cell['correctEveryRequest'] ?? null) === true, $failures);
        $counters = is_array($cell['counters'] ?? null) ? $cell['counters'] : [];
        // Uncached references execute every fragment of every request.
        if ($variant === 'r0naive' || $variant === 'r1optimized') {
            rc("$variant@$rate executes all fragments", $rint($counters['fragmentExecutions'] ?? null) === $products * $requests, $failures);
        }
    }
    // Fragment cache: correct under correct invalidation.
    $r2 = $byKey["r2fragmentCache@$rate"] ?? null;
    if (is_array($r2)) {
        $c2 = is_array($r2['counters'] ?? null) ? $r2['counters'] : [];
        // At zero mutation: each fragment executed exactly once — first request
        // only — every later render is a hit.
        if ($rate === 0) {
            rc('r2@0 fragments executed once each', $rint($c2['fragmentExecutions'] ?? null) === $products, $failures);
            rc('r2@0 hits cover later requests', $rint($c2['cacheHits'] ?? null) === $products * ($requests - 1), $failures);
        } else {
            // With mutation: invalidations must happen and re-execution must
            // exceed the zero-mutation floor.
            rc("r2@$rate invalidations occur", $rint($c2['invalidations'] ?? null) > 0, $failures);
            rc("r2@$rate re-execution above floor", $rint($c2['fragmentExecutions'] ?? null) > $products, $failures);
            rc("r2@$rate entries invalidated counted", $rint($c2['entriesInvalidated'] ?? null) > 0, $failures);
        }
    }
    // Negative control: without invalidation the cache must serve stale output
    // after mutation — proving the correctness probes exercise staleness.
    $r3 = $byKey["r3noInvalidation@$rate"] ?? null;
    if (is_array($r3)) {
        if ($rate === 0) {
            rc('r3@0 correct without mutations', ($r3['correctEveryRequest'] ?? null) === true, $failures);
        } else {
            rc("r3@$rate stale observed", ($r3['staleObserved'] ?? null) === true, $failures);
            rc("r3@$rate incorrect as expected", ($r3['correctEveryRequest'] ?? null) === false, $failures);
        }
    }
    // Page cache: at zero mutation exactly one page render then hits; with
    // mutation, full re-execution every mutated round.
    $r4 = $byKey["r4pageCache@$rate"] ?? null;
    if (is_array($r4)) {
        $c4 = is_array($r4['counters'] ?? null) ? $r4['counters'] : [];
        if ($rate === 0) {
            rc('r4@0 single page execution', $rint($c4['fragmentExecutions'] ?? null) === $products, $failures);
        } else {
            // Coarse invalidation cost: any mutation discards the whole page —
            // fragment executions return to the uncached level.
            rc("r4@$rate coarse invalidation cost", $rint($c4['fragmentExecutions'] ?? null) === $products * $requests, $failures);
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, "result-cache contract failures:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "result-cache contracts hold\n";
