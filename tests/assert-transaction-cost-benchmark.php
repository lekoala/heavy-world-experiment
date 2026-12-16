<?php

declare(strict_types=1);

$path = $argv[1] ?? null;
if (!is_string($path) || !is_file($path)) {
    fwrite(STDERR, "Usage: php tests/assert-transaction-cost-benchmark.php <artifact.json>\n");
    exit(2);
}

$decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($decoded)) {
    fwrite(STDERR, "Invalid transaction-cost artifact\n");
    exit(1);
}
$failures = [];

tcTrue(tcPath($decoded, ['schemaVersion']) === 1, 'schema version is 1', $failures);
tcTrue(tcPath($decoded, ['experiment']) === 'transaction-cost', 'experiment name is transaction-cost', $failures);
foreach (['php', 'postgresql', 'dependencies'] as $key) {
    tcTrue(tcPath($decoded, ['environment', $key]) !== null, 'environment key exists: ' . $key, $failures);
}
foreach (['transactionVariants', 'environments', 'orderWorkload', 'importWorkload', 'cpuScope'] as $key) {
    tcTrue(tcPath($decoded, ['protocol', $key]) !== null, 'protocol key exists: ' . $key, $failures);
}

$orderCells = [];
$orderCellList = tcPath($decoded, ['orderCells']);
if (is_array($orderCellList)) {
    foreach ($orderCellList as $cell) {
        if (!is_array($cell)) {
            $failures[] = 'invalid order cell payload';
            continue;
        }
        foreach (['profile', 'environment', 'variant', 'fixture', 'workload', 'operationsPerCycle', 'cycles'] as $key) {
            tcTrue(array_key_exists($key, $cell), 'order cell key exists: ' . $key, $failures);
        }
        $orderCells[tcKey(tcString(tcPath($cell, ['profile'])), tcString(tcPath($cell, ['environment'])), tcString(tcPath($cell, ['variant'])))] = $cell;
    }
}

$importCells = [];
$importCellList = tcPath($decoded, ['importCells']);
if (is_array($importCellList)) {
    foreach ($importCellList as $cell) {
        if (!is_array($cell)) {
            $failures[] = 'invalid import cell payload';
            continue;
        }
        foreach (['profile', 'environment', 'mode', 'fixture', 'workload', 'rowsPerCycle', 'cycles'] as $key) {
            tcTrue(array_key_exists($key, $cell), 'import cell key exists: ' . $key, $failures);
        }
        $importCells[tcKey(tcString(tcPath($cell, ['profile'])), tcString(tcPath($cell, ['environment'])), tcString(tcPath($cell, ['mode'])))] = $cell;
    }
}

$profiles = [];
foreach ($orderCells as $cell) {
    $profiles[tcString(tcPath($cell, ['profile']))] = true;
}
tcTrue($profiles !== [], 'artifact contains order cells', $failures);

foreach (array_keys($profiles) as $profile) {
    foreach (['shared', 'committed'] as $environment) {
        $orders = [];
        foreach (['t1', 't2', 't3'] as $variant) {
            $id = tcKey($profile, $environment, $variant);
            tcTrue(isset($orderCells[$id]), 'order cell exists: ' . $id, $failures);
            if (isset($orderCells[$id])) {
                $orders[$variant] = $orderCells[$id];
            }
        }
        if (count($orders) === 3) {
            assertOrderCells($orders, $profile, $environment, $failures);
        }

        $imports = [];
        foreach (['autocommit', 'single', 'batch10', 'batch50', 'resumable'] as $mode) {
            $id = tcKey($profile, $environment, $mode);
            tcTrue(isset($importCells[$id]), 'import cell exists: ' . $id, $failures);
            if (isset($importCells[$id])) {
                $imports[$mode] = $importCells[$id];
            }
        }
        if (count($imports) === 5) {
            assertImportCells($imports, $profile, $environment, $failures);
        }
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL  ' . $failure . "\n");
    }
    exit(1);
}

echo 'Transaction-cost artifact structural assertions passed' . "\n";

/** @param array<string,array<array-key,mixed>> $cells */
function assertOrderCells(array $cells, string $profile, string $environment, array &$failures): void
{
    $label = $profile . '/' . $environment;
    tcTrue(tcPath($cells['t1'], ['workload', 'resultState']) === tcPath($cells['t2'], ['workload', 'resultState']), 'T1/T2 order result states match for ' . $label, $failures);
    tcTrue(tcPath($cells['t1'], ['workload', 'resultState']) === tcPath($cells['t3'], ['workload', 'resultState']), 'T1/T3 order result states match for ' . $label, $failures);
    tcTrue(tcInt(tcPath($cells['t1'], ['workload', 'sql', 'testSqlCount'])) === tcInt(tcPath($cells['t2'], ['workload', 'sql', 'testSqlCount'])), 'T1/T2 application SQL counts match for ' . $label, $failures);
    tcTrue(tcInt(tcPath($cells['t3'], ['workload', 'sql', 'testSqlCount'])) < tcInt(tcPath($cells['t1'], ['workload', 'sql', 'testSqlCount'])), 'T3 reduces application SQL count for ' . $label, $failures);

    $tax1 = tcCategories($cells['t1'], ['workload', 'transactionTax']);
    $tax2 = tcCategories($cells['t2'], ['workload', 'transactionTax']);
    $tax3 = tcCategories($cells['t3'], ['workload', 'transactionTax']);
    if ($environment === 'shared') {
        tcTrue(($tax1['SAVEPOINT'] ?? 0) > 0, 'shared T1 emits nested savepoints for ' . $profile, $failures);
        tcTrue(($tax1['RELEASE SAVEPOINT'] ?? 0) > 0, 'shared T1 releases nested savepoints for ' . $profile, $failures);
        tcTrue($tax2 === [], 'shared T2 business workload emits no transaction control for ' . $profile, $failures);
        tcTrue($tax3 === [], 'shared T3 business workload emits no transaction control for ' . $profile, $failures);
        tcTrue(tcInt(tcPath($cells['t1'], ['workload', 'isolationOpenTax', 'categories', 'SAVEPOINT'])) === 1, 'shared order isolation opens one case savepoint for ' . $profile, $failures);
        tcTrue(tcInt(tcPath($cells['t1'], ['workload', 'isolationCloseTax', 'categories', 'ROLLBACK TO SAVEPOINT'])) === 1, 'shared order isolation rolls back one case savepoint for ' . $profile, $failures);
    } else {
        tcTrue(($tax1['SAVEPOINT'] ?? 0) > 0, 'committed T1 emits nested savepoints for ' . $profile, $failures);
        tcTrue(($tax2['SAVEPOINT'] ?? 0) === 0, 'committed T2 removes nested savepoints for ' . $profile, $failures);
        tcTrue(($tax3['SAVEPOINT'] ?? 0) === 0, 'committed T3 removes nested savepoints for ' . $profile, $failures);
        tcTrue(($tax1['BEGIN'] ?? 0) === ($tax2['BEGIN'] ?? -1), 'T1/T2 explicit order transactions match for ' . $profile, $failures);
        tcTrue(($tax1['BEGIN'] ?? 0) === ($tax3['BEGIN'] ?? -1), 'T1/T3 explicit order transactions match for ' . $profile, $failures);
        tcTrue(($tax1['COMMIT'] ?? 0) === ($tax1['BEGIN'] ?? -1), 'committed T1 order transactions commit for ' . $profile, $failures);
        tcTrue(tcInt(tcPath($cells['t1'], ['workload', 'transactionTax', 'explicitTransactionCount'])) > 0, 'committed T1 records transaction durations for ' . $profile, $failures);
    }

    $fixture1 = tcCategories($cells['t1'], ['fixture', 'transactionTax']);
    $fixture2 = tcCategories($cells['t2'], ['fixture', 'transactionTax']);
    $fixture3 = tcCategories($cells['t3'], ['fixture', 'transactionTax']);
    if ($environment === 'shared') {
        tcTrue(($fixture1['SAVEPOINT'] ?? 0) > ($fixture2['SAVEPOINT'] ?? 0), 'shared T2 fixture removes nested service savepoints for ' . $profile, $failures);
        tcTrue($fixture2 === $fixture3, 'shared T2/T3 fixture transaction-control shape matches for ' . $profile, $failures);
    } else {
        tcTrue(($fixture1['BEGIN'] ?? 0) === ($fixture2['BEGIN'] ?? -1), 'committed T1/T2 fixture top-level boundaries match for ' . $profile, $failures);
        tcTrue(($fixture3['BEGIN'] ?? 0) < ($fixture1['BEGIN'] ?? 0), 'committed T3 fixture removes explicit single-statement transactions for ' . $profile, $failures);
    }
}

/** @param array<string,array<array-key,mixed>> $cells */
function assertImportCells(array $cells, string $profile, string $environment, array &$failures): void
{
    $label = $profile . '/' . $environment;
    $firstState = tcPath($cells['autocommit'], ['workload', 'resultState']);
    $firstSql = tcInt(tcPath($cells['autocommit'], ['workload', 'sql', 'testSqlCount']));
    foreach (['single', 'batch10', 'batch50', 'resumable'] as $mode) {
        tcTrue(tcPath($cells[$mode], ['workload', 'resultState']) === $firstState, 'import result states match ' . $mode . ' for ' . $label, $failures);
        tcTrue(tcInt(tcPath($cells[$mode], ['workload', 'sql', 'testSqlCount'])) === $firstSql, 'import application SQL counts match ' . $mode . ' for ' . $label, $failures);
    }
    $autocommitTax = tcCategories($cells['autocommit'], ['workload', 'transactionTax']);
    $singleTax = tcCategories($cells['single'], ['workload', 'transactionTax']);
    $batch10Tax = tcCategories($cells['batch10'], ['workload', 'transactionTax']);
    $batch50Tax = tcCategories($cells['batch50'], ['workload', 'transactionTax']);
    $resumableTax = tcCategories($cells['resumable'], ['workload', 'transactionTax']);
    tcTrue($autocommitTax === [], 'autocommit import emits no explicit transaction control for ' . $label, $failures);
    tcTrue($resumableTax === [], 'resumable import emits no explicit transaction control for ' . $label, $failures);
    if ($environment === 'committed') {
        tcTrue(($singleTax['BEGIN'] ?? 0) === tcInt(tcPath($cells['single'], ['cycles'])), 'single committed import uses one transaction per cycle for ' . $profile, $failures);
        tcTrue(($batch10Tax['BEGIN'] ?? 0) === (int) ceil(tcInt(tcPath($cells['batch10'], ['rowsPerCycle'])) / 10) * tcInt(tcPath($cells['batch10'], ['cycles'])), 'batch10 committed import uses one transaction per batch for ' . $profile, $failures);
        tcTrue(($batch50Tax['BEGIN'] ?? 0) === (int) ceil(tcInt(tcPath($cells['batch50'], ['rowsPerCycle'])) / 50) * tcInt(tcPath($cells['batch50'], ['cycles'])), 'batch50 committed import uses one transaction per batch for ' . $profile, $failures);
    } else {
        tcTrue(($singleTax['SAVEPOINT'] ?? 0) === tcInt(tcPath($cells['single'], ['cycles'])), 'single shared import uses one case-nested savepoint per cycle for ' . $profile, $failures);
        tcTrue(($batch10Tax['SAVEPOINT'] ?? 0) === (int) ceil(tcInt(tcPath($cells['batch10'], ['rowsPerCycle'])) / 10) * tcInt(tcPath($cells['batch10'], ['cycles'])), 'batch10 shared import uses one savepoint per batch for ' . $profile, $failures);
        tcTrue(($batch50Tax['SAVEPOINT'] ?? 0) === (int) ceil(tcInt(tcPath($cells['batch50'], ['rowsPerCycle'])) / 50) * tcInt(tcPath($cells['batch50'], ['cycles'])), 'batch50 shared import uses one savepoint per batch for ' . $profile, $failures);
        tcTrue(tcInt(tcPath($cells['single'], ['workload', 'isolationOpenTax', 'categories', 'SAVEPOINT'])) === 1, 'shared import isolation opens one case savepoint for ' . $profile, $failures);
    }
    tcTrue(tcInt(tcPath($cells['resumable'], ['workload', 'resumableRetry', 'inserted'])) === 0, 'resumable retry inserts no duplicate rows for ' . $label, $failures);
    tcTrue(tcInt(tcPath($cells['resumable'], ['workload', 'resumableRetry', 'sql', 'testSqlCount'])) === tcInt(tcPath($cells['resumable'], ['rowsPerCycle'])), 'resumable retry performs one probe statement per row for ' . $label, $failures);
}

/** @param array<array-key,mixed> $cell @param list<string> $path @return array<string,int> */
function tcCategories(array $cell, array $path): array
{
    $value = tcPath($cell, [...$path, 'categories']);
    if (!is_array($value)) {
        return [];
    }
    $result = [];
    foreach ($value as $key => $count) {
        if (is_string($key) && is_numeric($count)) {
            $result[$key] = (int) $count;
        }
    }
    return $result;
}

/** @param array<array-key,mixed> $data @param list<string> $path */
function tcPath(array $data, array $path): mixed
{
    $current = $data;
    foreach ($path as $part) {
        if (!is_array($current) || !array_key_exists($part, $current)) {
            return null;
        }
        $current = $current[$part];
    }
    return $current;
}

function tcInt(mixed $value): int
{
    return is_numeric($value) ? (int) $value : 0;
}

function tcString(mixed $value): string
{
    return is_scalar($value) ? (string) $value : 'invalid';
}

function tcKey(string ...$parts): string
{
    return implode('|', $parts);
}

function tcTrue(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}
