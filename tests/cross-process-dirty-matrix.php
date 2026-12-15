<?php

declare(strict_types=1);

use HeavyWorld\CrossProcess\CrossProcessManager;
use HeavyWorld\CrossProcess\Runtime;

require dirname(__DIR__) . '/vendor/autoload.php';

$failures = [];
$run = 'dirty' . bin2hex(random_bytes(5));
$runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
$manager = CrossProcessManager::initialize($runtimeFile, $run, 'e4', 'probe');

function dirtyInvariant(array &$failures, string $name, bool $condition): void
{
    if ($condition) {
        echo "PASS  {$name}\n";
        return;
    }
    $failures[] = $name;
    echo "FAIL  {$name}\n";
}

function dirtyState(CrossProcessManager $manager): bool
{
    return (bool) $manager->state()['dirty'];
}

try {
    $operations = [
        'insert' => static function (CrossProcessManager $manager): void {
            $manager->mutateIndependent();
        },
        'update' => static function (CrossProcessManager $manager): void {
            $connection = $manager->connection();
            $connection['db']->execute('UPDATE stock_levels SET reserved = reserved WHERE product_id = 1');
        },
        'delete' => static function (CrossProcessManager $manager): void {
            $connection = $manager->connection();
            $connection['db']->execute('DELETE FROM stock_movements WHERE id = (SELECT MAX(id) FROM stock_movements)');
        },
        'truncate' => static function (CrossProcessManager $manager): void {
            $connection = $manager->connection();
            $connection['db']->execute('TRUNCATE stock_movements');
        },
    ];

    foreach ($operations as $name => $operation) {
        $manager->ensureClean();
        dirtyInvariant($failures, $name . ' starts clean', !dirtyState($manager));
        $operation($manager);
        dirtyInvariant($failures, $name . ' marks the world dirty', dirtyState($manager));
    }

    $manager->ensureClean();
    $connection = $manager->connection();
    $transactions = $connection['transactions'];
    $transactions->begin();
    $connection['db']->execute('INSERT INTO customers (email, name) VALUES (?, ?)', ['rolled-back@example.test', 'Rolled back']);
    $transactions->rollBack();
    dirtyInvariant($failures, 'rolled-back data changes do not mark the world dirty', !dirtyState($manager));

    try {
        $connection['db']->execute('INSERT INTO ref_categories (id, code, name) VALUES (999, ?, ?)', ['protected', 'Protected']);
        dirtyInvariant($failures, 'reference table protection rejects writes', false);
    } catch (Throwable) {
        dirtyInvariant($failures, 'reference table protection rejects writes', true);
    }

    $perimeter = $manager->perimeter();
    dirtyInvariant(
        $failures,
        'mutable perimeter is explicit and complete',
        count($perimeter['mutable']) === 9 && in_array('orders', $perimeter['mutable'], true) && in_array('world_dirty', $perimeter['actualTables'], true),
    );
} finally {
    $manager->dropArtifacts();
    foreach (['.json', '.events.ndjson', '.lock'] as $suffix) {
        @unlink(dirname(__DIR__) . '/runtime/' . $run . $suffix);
    }
}

if ($failures !== []) {
    fwrite(STDERR, 'Cross-process dirty matrix failed: ' . implode(', ', $failures) . "\n");
    exit(1);
}

echo "Cross-process dirty matrix passed\n";
