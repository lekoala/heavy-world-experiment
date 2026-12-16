<?php

declare(strict_types=1);

/**
 * Structural assertions for the scoped-cache-correctness artifact. The matrix
 * is the contract: verdicts per policy are themselves the measured evidence —
 * S1 must fail the mutation scenarios (negative control), S3/S4 must fail the
 * rollback scenarios (the failure that justifies transaction awareness) and S5
 * must pass everything at a measured disposal cost. No wall-clock thresholds.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/scoped-cache-correctness.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || ($artifact['suite'] ?? null) !== 'scoped-cache-correctness') {
    fwrite(STDERR, 'invalid scoped-cache-correctness artifact' . PHP_EOL);
    exit(1);
}
$failures = [];

function sc(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$cint = static function (mixed $value): int {
    return is_numeric($value) ? (int) $value : -1;
};

// Index cells by policy/scenario/shared.
$cells = [];
$cellList = $artifact['cells'] ?? [];
if (is_array($cellList)) {
    foreach ($cellList as $cell) {
        if (!is_array($cell) || !isset($cell['policy'], $cell['scenario']) || !is_string($cell['policy']) || !is_string($cell['scenario'])) {
            continue;
        }
        $shared = !empty($cell['sharedCache']) ? 'shared' : 'isolated';
        $cells[$cell['policy']][$cell['scenario']][$shared] = $cell;
    }
}

$policies = ['s0', 's1', 's2', 's3', 's4', 's5'];
$passScenarios = [
    'readRead', 'missingCreateRead', 'readUpdateRead', 'readDeleteRead',
    'listInsertList', 'countMutationCount', 'writeRollbackRead', 'savepointRollbackRead',
    'staleAuthorization', 'stableFactReuse',
    'aliasUpdateRead', 'aliasDeleteRead', 'missingIdCreateRead',
];
$mutationScenarios = [
    'missingCreateRead', 'readUpdateRead', 'readDeleteRead',
    'listInsertList', 'countMutationCount', 'staleAuthorization',
    'aliasUpdateRead', 'aliasDeleteRead', 'missingIdCreateRead',
];
$rollbackScenarios = ['writeRollbackRead', 'savepointRollbackRead'];
$infoScenarios = ['concurrentExternalCommit', 'crossScopeLeakage'];

// Matrix completeness.
foreach ($policies as $policy) {
    foreach (array_merge($passScenarios, $infoScenarios) as $scenario) {
        sc(isset($cells[$policy][$scenario]['isolated']), "matrix-complete-$policy-$scenario", $failures);
    }
    sc(isset($cells[$policy]['crossScopeLeakage']['shared']), "matrix-complete-$policy-shared-leakage", $failures);
}

// S0 baseline: the uncached contract itself must satisfy every correctness expectation.
foreach ($passScenarios as $scenario) {
    sc(($cells['s0'][$scenario]['isolated']['verdict'] ?? null) === 'pass', "s0-passes-$scenario", $failures);
}

// S1 negative control: without invalidation every mutation scenario must fail.
// If S1 ever passes these, the scenarios are not exercising staleness at all.
// The detail flags are the staleness evidence itself and are contracted too.
$s1Flags = [
    'missingCreateRead' => 'staleNegative',
    'readUpdateRead' => 'staleValue',
    'readDeleteRead' => 'stalePositive',
    'listInsertList' => 'staleMembership',
    'countMutationCount' => 'staleDerived',
    'staleAuthorization' => 'incorrectDecision',
    'aliasUpdateRead' => 'staleAlias',
    'aliasDeleteRead' => 'staleAliasPositive',
    'missingIdCreateRead' => 'staleNegativeById',
];
foreach ($mutationScenarios as $scenario) {
    sc(($cells['s1'][$scenario]['isolated']['verdict'] ?? null) === 'fail', "s1-negative-control-fails-$scenario", $failures);
    $flag = $s1Flags[$scenario];
    sc(!empty($cells['s1'][$scenario]['isolated']['detail'][$flag]), "s1-$scenario-evidence-$flag", $failures);
}

// S1 rollback blindness: the inside-transaction read must be incorrect
// (it never observes the write) even though the post-rollback verdict passes.
// The two correctness questions stay distinct.
sc(($cells['s1']['writeRollbackRead']['isolated']['detail']['insideTxCorrect'] ?? true) === false, 's1-blind-inside-transaction', $failures);
sc(($cells['s1']['writeRollbackRead']['isolated']['verdict'] ?? null) === 'pass', 's1-passes-post-rollback-by-blindness', $failures);
// Invalidating policies see their own writes inside the transaction.
foreach (['s3', 's4', 's5'] as $policy) {
    sc(!empty($cells[$policy]['writeRollbackRead']['isolated']['detail']['insideTxCorrect']), "$policy-read-your-writes-inside-transaction", $failures);
}

// S2 correct-by-abstention: passes everything but caches nothing mutable —
// zero hits outside the stable-fact scenario.
foreach ($passScenarios as $scenario) {
    sc(($cells['s2'][$scenario]['isolated']['verdict'] ?? null) === 'pass', "s2-passes-$scenario", $failures);
}
$s2MutableHits = 0;
foreach (['readRead', 'readUpdateRead', 'readDeleteRead'] as $scenario) {
    $cache = $cells['s2'][$scenario]['isolated']['cache'] ?? [];
    if (is_array($cache)) {
        $s2MutableHits += $cint($cache['hits'] ?? null);
    }
}
sc($s2MutableHits === 0, 's2-caches-nothing-mutable', $failures);
sc($cint($cells['s2']['stableFactReuse']['isolated']['cache']['hits'] ?? null) >= 1, 's2-caches-stable-facts', $failures);

// S3/S4 rollback failure: the evidence that justifies transaction awareness.
foreach (['s3', 's4'] as $policy) {
    foreach ($rollbackScenarios as $scenario) {
        sc(($cells[$policy][$scenario]['isolated']['verdict'] ?? null) === 'fail', "$policy-fails-$scenario", $failures);
        sc(!empty($cells[$policy][$scenario]['isolated']['detail']['reflectsRolledBackState']), "$scenario-$policy-reflects-rolled-back", $failures);
    }
    // Targeted/coarse invalidation is correct for committed mutations.
    foreach ($mutationScenarios as $scenario) {
        sc(($cells[$policy][$scenario]['isolated']['verdict'] ?? null) === 'pass', "$policy-passes-$scenario", $failures);
    }
}

// S5 passes every scenario and pays measurable disposal on rollback.
foreach ($passScenarios as $scenario) {
    sc(($cells['s5'][$scenario]['isolated']['verdict'] ?? null) === 'pass', "s5-passes-$scenario", $failures);
}
foreach ($rollbackScenarios as $scenario) {
    sc($cint($cells['s5'][$scenario]['isolated']['detail']['entriesDiscardedOnRollback'] ?? null) >= 1, "s5-pays-disposal-$scenario", $failures);
}

// Maintenance-work difference: coarse invalidation discards unaffected entries
// and costs extra re-reads where targeted invalidation does not.
sc($cint($cells['s3']['readUpdateRead']['isolated']['cache']['unaffectedDiscarded'] ?? null) === 0, 's3-discards-nothing-unaffected', $failures);
sc($cint($cells['s4']['readUpdateRead']['isolated']['cache']['unaffectedDiscarded'] ?? null) >= 1, 's4-discards-unaffected', $failures);
sc(
    $cint($cells['s4']['readUpdateRead']['isolated']['sqlCount'] ?? null) > $cint($cells['s3']['readUpdateRead']['isolated']['sqlCount'] ?? null),
    's4-costs-more-queries-than-s3',
    $failures,
);

// Cross-scope leakage: isolated scopes never leak; sharing the cache object
// across scopes leaks for every caching policy (negative control).
foreach (['s1', 's3', 's4', 's5'] as $policy) {
    sc(empty($cells[$policy]['crossScopeLeakage']['isolated']['detail']['leakedStaleValue']), "$policy-isolated-scopes-do-not-leak", $failures);
    sc(!empty($cells[$policy]['crossScopeLeakage']['shared']['detail']['leakedStaleValue']), "$policy-shared-cache-leaks", $failures);
    // Positive verification: isolated scope B must serve the committed value
    // itself, not merely something different from the stale one.
    sc(!empty($cells[$policy]['crossScopeLeakage']['isolated']['detail']['seesCommittedValue']), "$policy-isolated-sees-committed-value", $failures);
    sc(empty($cells[$policy]['crossScopeLeakage']['shared']['detail']['seesCommittedValue']), "$policy-shared-misses-committed-value", $failures);
}

// Freshness observation: uncached reads see external commits, cached ones do not.
sc(!empty($cells['s0']['concurrentExternalCommit']['isolated']['detail']['seesExternalCommit']), 's0-sees-external-commit', $failures);
sc(empty($cells['s3']['concurrentExternalCommit']['isolated']['detail']['seesExternalCommit']), 's3-misses-external-commit', $failures);

// Doctrine probe: the identity map is itself an S1-like scoped cache.
$probe = $artifact['doctrineIdentityMapProbe'] ?? [];
sc(is_array($probe) && !empty($probe['sameInstanceAcrossReads']), 'doctrine-identity-map-serves-same-instance', $failures);
sc(is_array($probe) && !empty($probe['staleAfterExternalCommit']), 'doctrine-identity-map-stale-after-external-commit', $failures);
sc(is_array($probe) && !empty($probe['freshAfterClear']), 'doctrine-clear-refreshes', $failures);
sc(is_array($probe) && !empty($probe['refreshKeepsIdentity']), 'doctrine-refresh-keeps-identity', $failures);
sc(is_array($probe) && !empty($probe['refreshUpdatesData']), 'doctrine-refresh-updates-data', $failures);
$divergence = is_array($probe) && is_array($probe['memoizedEntityDivergence'] ?? null) ? $probe['memoizedEntityDivergence'] : [];
sc(!empty($divergence['cacheServesOriginalInstance']), 'memoized-entity-survives-clear', $failures);
sc(!empty($divergence['cachedInstanceIsDetached']), 'memoized-entity-is-detached', $failures);
sc(!empty($divergence['cachedInstanceHoldsStaleName']), 'memoized-entity-holds-stale-state', $failures);
sc(!empty($divergence['emRefetchesFreshAfterClear']), 'em-refetches-fresh-after-clear', $failures);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . PHP_EOL);
    }
    exit(1);
}
echo 'scoped-cache-correctness assertions passed' . PHP_EOL;
