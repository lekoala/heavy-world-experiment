<?php

declare(strict_types=1);

/**
 * Structural plan contracts for the query-plan experiment. These assertions
 * check node types and index usage for specified access patterns — never exact
 * plan trees, exact costs or exact row estimates, and never a universal
 * sequential-scan prohibition (the aggregate-nonselective cell must keep its
 * sequential scan).
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/query-plans.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact)) {
    fwrite(STDERR, 'invalid query-plans artifact' . PHP_EOL);
    exit(1);
}
$failures = [];

function qp(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$cells = [];
$cellList = $artifact['cells'] ?? [];
if (is_array($cellList)) {
    foreach ($cellList as $cell) {
        if (is_array($cell) && isset($cell['cell'], $cell['indexConfig']) && is_string($cell['cell']) && is_string($cell['indexConfig'])) {
            $cells[$cell['cell'] . ':' . $cell['indexConfig']] = $cell;
        }
    }
}
foreach (['history-selective:intended', 'history-selective:dropped', 'history-selective:inadequate', 'history-nonselective:intended', 'aggregate-selective:intended', 'aggregate-nonselective:intended', 'categories-tiny:dropped'] as $expected) {
    qp(isset($cells[$expected]), 'plan cell present: ' . $expected, $failures);
}

$flag = static function (string $cell, string $key) use (&$cells): bool {
    return ($cells[$cell][$key] ?? null) === true;
};

// Intended invariant: selective paginated history must use the composite index
// without a sequential scan of orders and without an explicit sort.
qp($flag('history-selective:intended', 'usesCompositeIndex'), 'selective history uses the composite index under the intended configuration', $failures);
qp(!$flag('history-selective:intended', 'seqScanOrders'), 'selective history does not sequentially scan orders under the intended configuration', $failures);
qp(!$flag('history-selective:intended', 'hasSort'), 'selective history avoids an explicit sort under the intended configuration', $failures);

// Detection proof: dropping the index must surface the sequential scan AND the sort.
qp($flag('history-selective:dropped', 'seqScanOrders'), 'dropping the index produces a detectable sequential scan of orders', $failures);
qp($flag('history-selective:dropped', 'hasSort'), 'dropping the index produces a detectable explicit sort', $failures);

// Inadequate partial index: no plain sequential scan, but the ordering support
// is missing so the expensive sort remains — the middle-ground pathology.
qp(!$flag('history-selective:inadequate', 'seqScanOrders'), 'inadequate index avoids the plain sequential scan', $failures);
qp($flag('history-selective:inadequate', 'hasSort'), 'inadequate index still requires the explicit sort', $failures);
qp(!$flag('history-selective:inadequate', 'usesCompositeIndex'), 'inadequate configuration does not use the composite index', $failures);

// Counter-example 1: a sequential scan can be perfectly legitimate. The SAME
// aggregate SQL must scan selectively through the index for the selective
// customer and sequentially for the 40%-of-table customer — both correct.
qp(!$flag('aggregate-selective:intended', 'seqScanOrders'), 'selective aggregate reads through the index', $failures);
qp($flag('aggregate-nonselective:intended', 'seqScanOrders'), 'non-selective aggregate legitimately scans sequentially even with the composite index present', $failures);

// Counter-example 2: an index scan is not inherently efficient — the planner
// correctly scans the tiny categories table sequentially despite the pkey.
qp($flag('categories-tiny:dropped', 'seqScanCategories'), 'planner sequentially scans the tiny categories table despite the available pkey', $failures);

// Planner-override diagnostic is reported separately and must show the forced
// alternative costing at least as much as the natural sequential scan.
$diagnostic = $artifact['plannerOverrideDiagnostic'] ?? [];
qp(is_array($diagnostic) && isset($diagnostic['natural'], $diagnostic['forced']), 'planner override diagnostic present', $failures);
if (is_array($diagnostic) && isset($diagnostic['natural'], $diagnostic['forced'])) {
    qp(($diagnostic['natural']['seqScanOrders'] ?? null) === true, 'natural non-selective aggregate plan is the sequential scan', $failures);
    qp(($diagnostic['forced']['seqScanOrders'] ?? null) !== true, 'forced diagnostic plan avoids the sequential scan', $failures);
    qp(is_numeric($diagnostic['forced']['totalCost'] ?? null) && is_numeric($diagnostic['natural']['totalCost'] ?? null) && (float) $diagnostic['forced']['totalCost'] >= (float) $diagnostic['natural']['totalCost'], 'forced alternative does not beat the natural sequential scan cost', $failures);
}

// EXPLAIN ANALYZE probe exists, is separate, and actually executed.
$explainAnalyze = $artifact['explainAnalyze'] ?? [];
qp(is_numeric($explainAnalyze['historySelectiveIntended']['actualRows'] ?? null), 'explain analyze probe reports actual rows for the selective intended case', $failures);
qp(($explainAnalyze['historySelectiveIntended']['actualRows'] ?? 0) === 5, 'selective intended execution returns the 5 seeded orders', $failures);

// Execution evidence: the same SQL returns correct results.
qp(($artifact['execution']['historySelectiveRows'] ?? 0) === 5, 'selective customer history returns 5 orders', $failures);
qp(($artifact['execution']['historyNonselectiveRows'] ?? 0) === 20, 'non-selective customer history is bounded by the limit', $failures);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'ASSERT FAIL: ' . $failure . PHP_EOL);
    }
    exit(1);
}
fwrite(STDOUT, 'query-plans structural assertions passed' . PHP_EOL);
