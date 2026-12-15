#!/usr/bin/env php
<?php

declare(strict_types=1);

use HeavyWorld\CrossProcess\CrossProcessManager;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['iterations::', 'out::']);
$iterations = (int) ($options['iterations'] ?? 100);
$out = (string) ($options['out'] ?? 'benchmarks/results/cross-process-dirty-overhead.json');
$run = 'overhead' . bin2hex(random_bytes(4));
$runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
$manager = CrossProcessManager::initialize($runtimeFile, $run, 'e4', 'probe');
$connection = $manager->connection();
$db = $connection['db'];
$sql = 'UPDATE stock_levels SET reserved = reserved WHERE product_id = 1 AND warehouse_id = 1';

try {
    $withFirst = measureFirstMutation($db, $sql, $iterations);
    $withAlready = measureAlreadyDirty($db, $sql, $iterations);
    dropDirtyTriggers($db);
    $withoutFirst = measureFirstMutation($db, $sql, $iterations);
    $withoutAlready = measureAlreadyDirty($db, $sql, $iterations);

    $payload = [
        'schemaVersion' => 1,
        'experiment' => 'cross-process-isolation',
        'iterations' => $iterations,
        'operation' => $sql,
        'php' => PHP_VERSION,
        'results' => [
            'firstMutationWithTriggerMs' => round($withFirst, 3),
            'firstMutationWithoutTriggerMs' => round($withoutFirst, 3),
            'firstMutationOverheadPerStatementMs' => round(($withFirst - $withoutFirst) / $iterations, 5),
            'alreadyDirtyWithTriggerMs' => round($withAlready, 3),
            'alreadyDirtyWithoutTriggerMs' => round($withoutAlready, 3),
            'alreadyDirtyOverheadPerStatementMs' => round(($withAlready - $withoutAlready) / $iterations, 5),
        ],
    ];
    if (!is_dir(dirname($out))) {
        mkdir(dirname($out), 0777, true);
    }
    file_put_contents($out, json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo json_encode($payload['results'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} finally {
    $manager->dropArtifacts();
    foreach (['.json', '.events.ndjson', '.lock'] as $suffix) {
        @unlink(dirname(__DIR__) . '/runtime/' . $run . $suffix);
    }
}

function measureFirstMutation(\Kaly\Db\Database $db, string $sql, int $iterations): float
{
    $total = 0.0;
    for ($i = 0; $i < $iterations; $i++) {
        $db->execute('UPDATE world_dirty SET dirty = FALSE WHERE id = 1');
        $operationStart = microtime(true);
        $db->execute($sql);
        $total += microtime(true) - $operationStart;
    }
    return $total * 1000;
}

function measureAlreadyDirty(\Kaly\Db\Database $db, string $sql, int $iterations): float
{
    $db->execute('UPDATE world_dirty SET dirty = TRUE WHERE id = 1');
    $start = microtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $db->execute($sql);
    }
    return (microtime(true) - $start) * 1000;
}

function dropDirtyTriggers(\Kaly\Db\Database $db): void
{
    $tables = ['categories', 'products', 'warehouses', 'stock_levels', 'customers', 'orders', 'order_lines', 'stock_movements', 'payments'];
    foreach ($tables as $table) {
        foreach (['insert', 'update', 'delete', 'truncate'] as $operation) {
            $db->execute('DROP TRIGGER IF EXISTS world_dirty_' . $operation . ' ON ' . $table);
        }
    }
}
