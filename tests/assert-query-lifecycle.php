<?php

declare(strict_types=1);

/**
 * Structural contracts for the query-lifecycle (C4) artifacts. Timings are
 * never asserted; statement lifecycle counts, correctness outcomes and
 * compilation-cache evidence are.
 *
 * Usage: php tests/assert-query-lifecycle.php [query-lifecycle.json] [orm-compile-cost.json]
 */

$root = dirname(__DIR__);
$qlPath = $argv[1] ?? $root . '/benchmarks/results/query-lifecycle.json';
$ormPath = $argv[2] ?? $root . '/benchmarks/results/orm-compile-cost.json';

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
    $tag = 'l' . $qint($cell['latencyMs'] ?? null) . '-r' . $rows;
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
    // Protocol evidence: emulated prepares never reach the server.
    qlc("$tag/q5emulated zero server statements", $qint($q5['serverPrepared'] ?? null) === 0, $failures);
}

// Correctness probes.
$probes = $ql['probes'] ?? [];
if (is_array($probes)) {
    $rollback = $probes['reuseAfterRollback'] ?? [];
    if (is_array($rollback)) {
        qlc('reuseAfterRollback correct', ($rollback['correct'] ?? null) === true, $failures);
        qlc('reuseAfterRollback reuse succeeds', ($rollback['reuseSucceeds'] ?? null) === true, $failures);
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

// ORM compilation contracts (C4.2): compilation artifacts are what the query
// cache retains — hits must equal repetitions beyond the first per shape.
$results = $orm['results'] ?? [];
$compile = is_array($results) && is_array($results['compile'] ?? null) ? $results['compile'] : [];
$c2 = is_array($compile['c2arrayCacheNewQuery'] ?? null) ? $compile['c2arrayCacheNewQuery'] : [];
$evidence = is_array($c2['cacheEvidence'] ?? null) ? $c2['cacheEvidence'] : [];
$distinct = $qint($orm['distinctShapes'] ?? null);
$repsPerShape = $qint($orm['repsPerShape'] ?? null);
qlc('orm c2 cache misses = distinct shapes', $qint($evidence['misses'] ?? null) === $distinct, $failures);
qlc('orm c2 cache hits = repetitions beyond first', $qint($evidence['hits'] ?? null) === $distinct * $repsPerShape - $distinct, $failures);
$boot = is_array($results) && is_array($results['boot'] ?? null) ? $results['boot'] : [];
$bootCached = is_array($boot['metadataCached'] ?? null) ? $boot['metadataCached'] : [];
$bootUncached = is_array($boot['uncached'] ?? null) ? $boot['uncached'] : [];
qlc(
    'orm boot metadata cache faster structurally',
    is_numeric($bootCached['medianMs'] ?? null) && is_numeric($bootUncached['medianMs'] ?? null)
        && (float) $bootCached['medianMs'] < (float) $bootUncached['medianMs'],
    $failures
);

if ($failures !== []) {
    fwrite(STDERR, "query-lifecycle contract failures:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "query-lifecycle contracts hold\n";
