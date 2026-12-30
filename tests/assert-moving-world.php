<?php

declare(strict_types=1);

/**
 * Structural gate for the Moving World artifact. This assertion freezes the
 * correctness shape of the corpus, not environment-dependent timings.
 *
 * Usage: php tests/assert-moving-world.php [artifact.json]
 */

$artifactPath = $argv[1] ?? 'benchmarks/results/moving-world.json';
if (!is_file($artifactPath)) {
    fwrite(STDERR, "artifact missing: {$artifactPath}\n");
    exit(1);
}
$decoded = json_decode((string) file_get_contents($artifactPath), true);
if (!is_array($decoded) || !isset($decoded['summaries'], $decoded['groundTruth'], $decoded['cells'])) {
    fwrite(STDERR, "artifact malformed\n");
    exit(1);
}
/** @var array{experiment?:mixed,protocolVersion?:mixed,sessionsPerRevision?:mixed,summaries:array<string,array<string,mixed>>,groundTruth:list<array<string,mixed>>,cells:list<array<string,mixed>>,repetitions?:list<array<string,mixed>>} $artifact */
$artifact = $decoded;

$failures = [];
function mwCheck(string $label, bool $condition, array &$failures): void
{
    if (!$condition) {
        $failures[] = $label;
    }
}

mwCheck('experiment identity', ($artifact['experiment'] ?? null) === 'moving-world', $failures);
mwCheck('protocol identity', ($artifact['protocolVersion'] ?? null) === 'moving-world-1', $failures);
mwCheck('two sessions per revision', ($artifact['sessionsPerRevision'] ?? null) === 2, $failures);

$summaries = $artifact['summaries'];
foreach (['A', 'B', 'C', 'D', 'Dx', 'E'] as $strategy) {
    mwCheck("summary {$strategy} exists", isset($summaries[$strategy]), $failures);
}
if ($failures !== []) {
    fwrite(STDERR, "FAIL moving-world\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

$expectedConstructions = ['A' => 20, 'B' => 10, 'C' => 9, 'D' => 8, 'Dx' => 7, 'E' => 1];
foreach ($expectedConstructions as $strategy => $expected) {
    $actual = $summaries[$strategy]['artifactConstructions'] ?? null;
    mwCheck("{$strategy} constructions ({$actual}, expected {$expected})", $actual === $expected, $failures);
}

$expectedUnnecessary = ['A' => 15, 'B' => 5, 'C' => 4, 'D' => 3, 'Dx' => 3, 'E' => 0];
foreach ($expectedUnnecessary as $strategy => $expected) {
    $actual = $summaries[$strategy]['unnecessaryInvalidations'] ?? null;
    mwCheck("{$strategy} unnecessary invalidations ({$actual}, expected {$expected})", $actual === $expected, $failures);
}

foreach (['A', 'B', 'C', 'D'] as $strategy) {
    mwCheck("{$strategy} has no stale artifact", ($summaries[$strategy]['undetectedStaleArtifacts'] ?? null) === 0, $failures);
}
foreach (['A', 'B', 'C', 'D', 'Dx', 'E'] as $strategy) {
    mwCheck("{$strategy} has no worker failure", ($summaries[$strategy]['workerFailures'] ?? null) === 0, $failures);
}
mwCheck('Dx detects the incomplete perimeter twice', ($summaries['Dx']['undetectedStaleArtifacts'] ?? null) === 2, $failures);
mwCheck('E negative control is persistently stale after the first data change', ($summaries['E']['undetectedStaleArtifacts'] ?? null) === 12, $failures);
mwCheck('E negative control still has apparently valid early reuse', ($summaries['E']['validCacheHits'] ?? null) === 7, $failures);
mwCheck('D reuses every clean artifact it keeps', ($summaries['D']['validCacheHits'] ?? null) === ($summaries['D']['artifactRestorations'] ?? null), $failures);
mwCheck('scoped inspection reads fewer bytes than broad inspection', ($summaries['D']['bytesInspected'] ?? PHP_INT_MAX) < ($summaries['C']['bytesInspected'] ?? 0), $failures);
mwCheck('revision-bound inspection reads no source bytes', ($summaries['B']['bytesInspected'] ?? null) === 0, $failures);

foreach (['A', 'B', 'C', 'D', 'Dx', 'E'] as $strategy) {
    foreach (['validityCheckingCpuMs', 'constructionCpuMs', 'restorationCpuMs', 'validationCpuMs', 'cumulativeWorkflowCpuMs', 'transactionSqlCount'] as $key) {
        mwCheck("{$strategy} reports {$key}", array_key_exists($key, $summaries[$strategy]), $failures);
    }
}

$truth = $artifact['groundTruth'];
mwCheck('ground truth has ten revisions', count($truth) === 10, $failures);
$canonicalChange = [];
$previous = null;
foreach ($truth as $row) {
    $revision = (string) ($row['revision'] ?? '');
    $canonicalChange[$revision] = $previous !== null && ($row['canonicalSha256'] ?? null) !== $previous;
    $previous = $row['canonicalSha256'] ?? null;
}
foreach (['r01', 'r02', 'r03', 'r07', 'r08'] as $revision) {
    mwCheck("{$revision} does not change canonical truth", ($canonicalChange[$revision] ?? true) === false, $failures);
}
foreach (['r04', 'r05', 'r06', 'r09'] as $revision) {
    mwCheck("{$revision} changes canonical truth", ($canonicalChange[$revision] ?? false) === true, $failures);
}

$cellGroups = [];
if (isset($artifact['repetitions'])) {
    foreach ($artifact['repetitions'] as $index => $repetition) {
        if (isset($repetition['cells']) && is_array($repetition['cells'])) {
            $cellGroups['repetition ' . ($index + 1)] = $repetition['cells'];
        }
    }
}
if ($cellGroups === []) {
    $cellGroups['primary artifact'] = $artifact['cells'];
}
foreach ($cellGroups as $groupLabel => $groupCells) {
    foreach ($groupCells as $cell) {
        if (($cell['decision'] ?? null) !== 'construct') {
            continue;
        }
        $label = sprintf(
            '%s %s/%s session %s fresh construction matches canonical truth',
            $groupLabel,
            (string) ($cell['strategy'] ?? '?'),
            (string) ($cell['revision'] ?? '?'),
            (string) ($cell['session'] ?? '?'),
        );
        mwCheck($label, ($cell['canonicalEqual'] ?? false) === true, $failures);
    }
}

$cells = $artifact['cells'];
$validationCounts = [];
foreach ($cells as $cell) {
    $strategy = (string) ($cell['strategy'] ?? '');
    $validationCounts[$strategy] = ($validationCounts[$strategy] ?? 0) + ((($cell['validationAttempted'] ?? false) === true) ? 1 : 0);
}
foreach (['A', 'B', 'C', 'D', 'Dx', 'E'] as $strategy) {
    mwCheck("{$strategy} executes the same validation scenario in every session", ($validationCounts[$strategy] ?? null) === 20, $failures);
}

if ($failures !== []) {
    fwrite(STDERR, "FAIL moving-world\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "PASS moving-world structural contracts\n";
