<?php

declare(strict_types=1);

/**
 * Structural contracts for the query-lifecycle (C4) artifacts. Timings are
 * never asserted; statement lifecycle counts, correctness outcomes and
 * compilation-cache evidence are.
 *
 * Usage: php tests/assert-query-lifecycle.php [query-lifecycle.json] [orm-compile-cost.json] [plan-selectivity.json]
 */

$root = dirname(__DIR__);
$qlPath = $argv[1] ?? $root . '/benchmarks/results/query-lifecycle.json';
$ormPath = $argv[2] ?? $root . '/benchmarks/results/orm-compile-cost.json';
$planPath = $argv[3] ?? $root . '/benchmarks/results/plan-selectivity.json';

foreach ([$qlPath, $ormPath] as $required) {
    if (!is_file($required)) {
        fwrite(STDERR, 'missing artifact: ' . $required . PHP_EOL);
        exit(2);
    }
}

/** @return array<array-key,mixed> */
$load = static function (string $path): array {
    $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    return is_array($decoded) ? $decoded : [];
};

$ql = $load($qlPath);
$orm = $load($ormPath);

$failures = [];

function qlc(string $name, bool $condition, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$qint = static function (mixed $value): int {
    return is_numeric($value) ? (int) $value : -1;
};

$cells = $ql['cells'] ?? [];
qlc('matrix-has-cells', is_array($cells) && count($cells) >= 2, $failures);

foreach (is_array($cells) ? $cells : [] as $cell) {
    if (!is_array($cell)) {
        continue;
    }
    $rows = $qint($cell['rows'] ?? null);
    $tag = 'l' . $qint($cell['latencyMs'] ?? null) . '-r' . $rows . '-' . (string) ($cell['transaction'] ?? '?');
    $variants = $cell['variants'] ?? [];
    if (!is_array($variants)) {
        continue;
    }
    foreach ($variants as $variant => $v) {
        if (!is_array($v)) {
            continue;
        }
        qlc("$tag/$variant correctness", ($v['correct'] ?? null) === true, $failures);
        qlc("$tag/$variant inserted rows", $qint($v['insertedRows'] ?? null) === $rows, $failures);
        // Complete row-value verification must hold in EVERY cycle, and
        // per-cycle measurements must be preserved.
        $perCycle = is_array($v['perCycle'] ?? null) ? $v['perCycle'] : [];
        qlc("$tag/$variant per-cycle measurements present", count($perCycle) >= 2, $failures);
        foreach ($perCycle as $cycleIdx => $cycleRow) {
            if (is_array($cycleRow)) {
                qlc("$tag/$variant cycle $cycleIdx correct", ($cycleRow['correct'] ?? null) === true, $failures);
            }
        }
    }
    $pick = static function (string $variant) use ($variants): array {
        $v = $variants[$variant] ?? [];
        return is_array($v) ? $v : [];
    };
    $q1 = $pick('q1fresh');
    $q2 = $pick('q2reused');
    $q3 = $pick('q3grouped');
    $q4 = $pick('q4kalydb');
    $q5 = $pick('q5emulatedReused');
    // Statement lifecycle structure: fresh-per-operation and the existing
    // abstraction prepare once per row; explicit reuse prepares once;
    // grouped SQL prepares once per chunk.
    qlc("$tag/q1fresh prepares per row", $qint($q1['prepares'] ?? null) === $rows, $failures);
    qlc("$tag/q4kalydb prepares per row", $qint($q4['prepares'] ?? null) === $rows, $failures);
    qlc("$tag/q2reused single prepare", $qint($q2['prepares'] ?? null) === 1, $failures);
    qlc("$tag/q5emulated single prepare", $qint($q5['prepares'] ?? null) === 1, $failures);
    qlc("$tag/q3grouped chunked prepares", $qint($q3['prepares'] ?? null) === (int) ceil($rows / 100), $failures);
    qlc("$tag/q1fresh executes per row", $qint($q1['executes'] ?? null) === $rows, $failures);
    qlc("$tag/q2reused executes per row", $qint($q2['executes'] ?? null) === $rows, $failures);
    qlc("$tag/q4kalydb executes per row", $qint($q4['executes'] ?? null) === $rows, $failures);
    // Protocol evidence: emulated prepares never reach the server. The field
    // counts LIVE server-side statements, distinct from cumulative prepare work.
    qlc("$tag/q5emulated zero live server statements", $qint($q5['liveServerPrepared'] ?? null) === 0, $failures);
}

// Correctness probes.
$probes = $ql['probes'] ?? [];
if (is_array($probes)) {
    $rollback = $probes['reuseAfterRollback'] ?? [];
    if (is_array($rollback)) {
        qlc('reuseAfterRollback correct', ($rollback['correct'] ?? null) === true, $failures);
        qlc('reuseAfterRollback reuse succeeds', ($rollback['reuseSucceeds'] ?? null) === true, $failures);
    }
    $connLifetime = $probes['connectionLifetime'] ?? [];
    if (is_array($connLifetime)) {
        // Uninstrumented PDO, real backend identifiers: the statement pins the
        // backend while alive; the backend dies once the statement is dropped.
        qlc('connectionLifetime backend pinned by statement', ($connLifetime['backendAliveAfterHandleDroppedWhileStatementLives'] ?? null) === true, $failures);
        qlc('connectionLifetime backend released with statement', ($connLifetime['backendAliveAfterStatementDropped'] ?? null) === false, $failures);
    }
    $types = $probes['typeFidelity'] ?? [];
    if (is_array($types)) {
        $native = is_array($types['native'] ?? null) ? $types['native'] : [];
        $emulated = is_array($types['emulated'] ?? null) ? $types['emulated'] : [];
        qlc('typeFidelity native false stored', ($native['falseIsStoredFalse'] ?? null) === true, $failures);
        qlc('typeFidelity emulated false stored', ($emulated['falseIsStoredFalse'] ?? null) === true, $failures);
        qlc('typeFidelity native null stored', ($native['nullNameStored'] ?? null) === true, $failures);
    }
}

// ORM compilation contracts (C4.2).
$results = $orm['results'] ?? [];
$evidence = is_array($results) && is_array($results['compileCacheEvidence'] ?? null) ? $results['compileCacheEvidence'] : [];
qlc('orm query cache hits exact', $qint($evidence['hits'] ?? null) === $qint($evidence['expectedHits'] ?? -1) && $qint($evidence['expectedHits'] ?? null) > 0, $failures);
qlc('orm query cache misses exact', $qint($evidence['misses'] ?? null) === $qint($evidence['expectedMisses'] ?? -1), $failures);
$uncachedEvidence = is_array($results) && is_array($results['uncachedEvidence'] ?? null) ? $results['uncachedEvidence'] : [];
qlc('orm useQueryCache(false) zero cache traffic', $qint($uncachedEvidence['cacheTouchesWithUseQueryCacheFalse'] ?? null) === 0, $failures);
// Boot probes exist for all three cache modes, each measured in fresh processes.
$boot = is_array($results) && is_array($results['boot'] ?? null) ? $results['boot'] : [];
foreach (['none', 'filesystemCold', 'filesystemWarm'] as $bootVariant) {
    $bootRow = is_array($boot[$bootVariant] ?? null) ? $boot[$bootVariant] : [];
    qlc("orm boot $bootVariant measured in fresh processes", is_array($bootRow['perCycleMs'] ?? null) && count($bootRow['perCycleMs']) >= 2, $failures);
}

// Plan selectivity contracts (read side): the forced generic plan for the
// common (unselective) parameter differs from what a custom plan chooses —
// the generic-plan inversion is the structural evidence.
if (is_file($planPath)) {
    $plan = $load($planPath);
    $planResults = $plan['results'] ?? [];
    if (is_array($planResults)) {
        $common = is_array($planResults['common'] ?? null) ? $planResults['common'] : [];
        $sequence = is_array($common['sequence'] ?? null) ? $common['sequence'] : [];
        $firstCustom = is_array($sequence[0] ?? null) ? (string) ($sequence[0]['node'] ?? '') : '';
        qlc('plan-selectivity custom plan for common param is not the generic one', $firstCustom !== '' && $firstCustom !== ($common['forcedGenericNode'] ?? ''), $failures);
        $rare = is_array($planResults['rare'] ?? null) ? $planResults['rare'] : [];
        qlc('plan-selectivity rare param uses index', ($rare['forcedGenericNode'] ?? null) === 'index', $failures);
    }
}

if ($failures !== []) {
    fwrite(STDERR, "query-lifecycle contract failures:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "query-lifecycle contracts hold\n";
