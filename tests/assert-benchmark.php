#!/usr/bin/env php
<?php

declare(strict_types=1);

$file = $argv[1] ?? null;
if (!is_string($file) || !is_file($file)) {
    fwrite(STDERR, "Usage: php tests/assert-benchmark.php <benchmark.json>\n");
    exit(2);
}

$document = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($document)) {
    fwrite(STDERR, "Benchmark JSON is not an object\n");
    exit(1);
}
$rows = $document['results'] ?? null;
if (!is_array($rows)) {
    fwrite(STDERR, "Benchmark JSON has no results list\n");
    exit(1);
}

$results = [];
foreach ($rows as $result) {
    if (is_array($result) && is_string($result['strategy'] ?? null)) {
        $results[$result['strategy']] = $result;
    }
}

$failures = [];
foreach (['a', 'b', 'c'] as $strategy) {
    benchmarkExpect($failures, 'strategy ' . strtoupper($strategy) . ' exists', isset($results[$strategy]));
}
if ($failures !== []) {
    fwrite(STDERR, 'Missing benchmark strategies: ' . implode(', ', $failures) . "\n");
    exit(1);
}
$failures = [];

benchmarkExpect($failures, 'strategy A passes', benchmarkValue($results['a'], 'exitCode') === 0);
benchmarkExpect($failures, 'strategy B fails as the invalid counterexample', benchmarkValue($results['b'], 'exitCode') !== 0);
benchmarkExpect($failures, 'strategy C passes', benchmarkValue($results['c'], 'exitCode') === 0);
benchmarkExpect($failures, 'strategy B has failures', (int) benchmarkValue($results['b'], 'runnerReport', 'totals', 'failed') > 0);
benchmarkExpect($failures, 'strategy A rebuild count', benchmarkValue($results['a'], 'metrics', 'worldBuildCount') === 57);
benchmarkExpect($failures, 'strategy B world count', benchmarkValue($results['b'], 'metrics', 'worldBuildCount') === 1);
benchmarkExpect($failures, 'strategy C world count', benchmarkValue($results['c'], 'metrics', 'worldBuildCount') === 1);
benchmarkExpect($failures, 'strategy A seed statements', benchmarkValue($results['a'], 'metrics', 'seedSqlCount') === 95874);
benchmarkExpect($failures, 'shared-world seed statements', benchmarkValue($results['c'], 'metrics', 'seedSqlCount') === 1682);
benchmarkExpect($failures, 'shared-world test statements', benchmarkValue($results['c'], 'metrics', 'testSqlCount') === 322);
benchmarkExpect($failures, 'shared-world transaction statements', benchmarkValue($results['c'], 'metrics', 'transactionSqlCount') === 1508);
benchmarkExpect($failures, 'shared-world connection count', benchmarkValue($results['c'], 'metrics', 'connectionCount') === 2);

if ($failures !== []) {
    fwrite(STDERR, "Benchmark structural invariants failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "Benchmark structural invariants passed\n";

/** @param list<string> $failures */
function benchmarkExpect(array &$failures, string $name, bool $condition): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

function benchmarkValue(mixed $value, string ...$keys): mixed
{
    foreach ($keys as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            return null;
        }
        $value = $value[$key];
    }

    return $value;
}
