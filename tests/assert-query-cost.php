<?php

declare(strict_types=1);

/**
 * Structural contracts for the query-cost experiment. These assertions
 * classify growth shape and diagnostic signals — never wall-clock thresholds,
 * and never a universal constant query-count requirement (Q4 must pass while
 * growing stepwise).
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/query-cost.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact)) {
    fwrite(STDERR, 'invalid query-cost artifact' . PHP_EOL);
    exit(1);
}
$failures = [];

function qc(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$cells = [];
$cellList = $artifact['cells'] ?? [];
if (is_array($cellList)) {
    foreach ($cellList as $cell) {
        if (is_array($cell) && isset($cell['variant'], $cell['scale']) && is_string($cell['variant']) && is_numeric($cell['scale'])) {
            $cells[$cell['variant']][(int) $cell['scale']] = $cell;
        }
    }
}
$scales = array_map('intval', $artifact['scales'] ?? []);
$minScale = min($scales);
$maxScale = max($scales);

// Correctness: every scale must produce identical observable results.
$correctnessList = $artifact['correctness'] ?? [];
if (is_array($correctnessList)) {
    foreach ($correctnessList as $scale => $result) {
        qc(is_array($result) && ($result['identical'] ?? false) === true, 'correctness identical at scale ' . $scale, $failures);
    }
}

// Instrumentation canary: the suite must observe SQL at all.
qc(($artifact['diagnostics']['canary']['observed'] ?? false) === true, 'instrumentation canary observed', $failures);
qc(($artifact['diagnostics']['nestedCapture']['inclusive'] ?? false) === true, 'nested captures are inclusive', $failures);
qc(($artifact['diagnostics']['failureBoundary']['assertionRunsAfterClose'] ?? false) === true, 'assertion propagation outside the failure boundary', $failures);
qc(($artifact['diagnostics']['fingerprints']['enabled'] ?? false) === true, 'parameter fingerprints verified enabled', $failures);
qc(($artifact['diagnostics']['observationBoundary']['boundaryConfirmed'] ?? false) === true, 'transaction-control/native-PDO observation boundary documented and verified', $failures);
qc(($artifact['requestScope']['responded'] ?? false) === true, 'request-scoped measurement responded', $failures);
qc((int) ($artifact['requestScope']['headers']['X-Query-Count'] ?? 0) > 0, 'request-scoped capture measured queries', $failures);

// Every expected variant x scale cell must be present.
foreach (['q0', 'q1', 'q2', 'q3', 'q4'] as $variant) {
    foreach ($scales as $scale) {
        qc(isset($cells[$variant][$scale]), 'cell present: ' . $variant . ' at scale ' . $scale, $failures);
    }
}

$q = static function (string $variant, int $scale, string $key) use (&$cells): float {
    $value = $cells[$variant][$scale][$key] ?? -1;
    return is_numeric($value) ? (float) $value : -1.0;
};

// Q0 reference: constant query count across scales.
qc($q('q0', $minScale, 'queryCount') === $q('q0', $maxScale, 'queryCount'), 'q0 query count is constant across scales', $failures);
qc($q('q0', $maxScale, 'repeatedReadShapeCount') === 0.0, 'q0 shows no repeated-read signal', $failures);

// Growth must be monotonic non-decreasing across consecutive scales, not only at the extremes.
foreach (['q0', 'q1', 'q2', 'q3', 'q4'] as $variant) {
    $previous = null;
    foreach ($scales as $scale) {
        $count = $q($variant, $scale, 'queryCount');
        if ($previous !== null) {
            qc($count >= $previous, $variant . ' query count is monotonic non-decreasing at scale ' . $scale, $failures);
        }
        $previous = $count;
    }
}

// Q1 N+1: linear growth — the max-scale count must be a large multiple of the min-scale count.
$q1min = $q('q1', $minScale, 'queryCount');
$q1max = $q('q1', $maxScale, 'queryCount');
qc($q1min > 0 && $q1max >= 10 * $q1min, 'q1 grows linearly (>=10x from min to max scale)', $failures);
qc($q('q1', $maxScale, 'repeatedReadShapeCount') >= 1.0, 'q1 repeated-read diagnostic fires', $failures);
qc($q('q1', $maxScale, 'distinctShapeCount') <= 6.0, 'q1 keeps few distinct shapes (same SQL, different parameters)', $failures);

// Q2 repeated identical reads: duplicate-read diagnostic must fire while shapes stay constant.
qc($q('q2', $maxScale, 'duplicateReadShapeCount') >= 1.0, 'q2 duplicate-read diagnostic fires', $failures);
qc($q('q2', $maxScale, 'queryCount') > $q('q2', $minScale, 'queryCount'), 'q2 query count grows', $failures);
qc($q('q2', $maxScale, 'distinctShapeCount') === $q('q2', $minScale, 'distinctShapeCount'), 'q2 distinct shapes stay constant', $failures);

// Q3 distinct shapes: distinct shape count must grow with scale, and the
// repetition diagnostics must be silenced even though the work grows linearly —
// the exact blindness this negative control exists to prove.
qc($q('q3', $maxScale, 'distinctShapeCount') >= 10 * $q('q3', $minScale, 'distinctShapeCount'), 'q3 distinct shapes grow linearly', $failures);
qc($q('q3', $maxScale, 'queryCount') >= 10 * $q('q3', $minScale, 'queryCount'), 'q3 query count grows linearly', $failures);
qc($q('q3', $maxScale, 'repeatedReadShapeCount') === 0.0, 'q3 repeated-read signal is silenced by per-execution annotations', $failures);
qc($q('q3', $maxScale, 'duplicateReadShapeCount') === 0.0, 'q3 duplicate-read signal is silenced by per-execution annotations', $failures);

// Q4 legitimate batching: grows, but far slower than q1, and shapes stay bounded.
$q4max = $q('q4', $maxScale, 'queryCount');
qc($q4max > $q('q4', $minScale, 'queryCount'), 'q4 grows stepwise (not constant)', $failures);
qc($q4max <= $q1max / 10, 'q4 stays at least an order of magnitude below q1 at max scale', $failures);
qc($q('q4', $maxScale, 'distinctShapeCount') <= 6.0, 'q4 distinct shapes stay bounded', $failures);

// P2.4: repeated-read signals are not universally regressions — q4 legitimately
// triggers the repeated-read shape signal at scales above one chunk. The
// diagnostic is a suspicion, and exemptions stay visible, local and justified.
qc(($artifact['diagnostics']['legitimateRepetition']['duplicateReadShapeCount'] ?? 0) >= 1, 'legitimate repetition case produces a visible duplicate-read signal', $failures);
qc(is_string($artifact['diagnostics']['legitimateRepetition']['justification'] ?? null), 'legitimate repetition carries an explicit justification', $failures);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'ASSERT FAIL: ' . $failure . PHP_EOL);
    }
    exit(1);
}
fwrite(STDOUT, 'query-cost structural assertions passed' . PHP_EOL);
