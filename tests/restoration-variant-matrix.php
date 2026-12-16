<?php

declare(strict_types=1);

use HeavyWorld\CrossProcess\CrossProcessManager;

require dirname(__DIR__) . '/vendor/autoload.php';

$variants = [
    'r0' => ['dirtyTriggers' => 36, 'dirtyTable' => true],
    'r1' => ['dirtyTriggers' => 0, 'dirtyTable' => false],
    'r2' => ['dirtyTriggers' => 36, 'dirtyTable' => true],
    'r3' => ['dirtyTriggers' => 36, 'dirtyTable' => true],
    'r4' => ['dirtyTriggers' => 36, 'dirtyTable' => true],
];
$tables = ['categories', 'products', 'warehouses', 'stock_levels', 'customers', 'orders', 'order_lines', 'stock_movements', 'payments'];
$failures = [];

foreach ($variants as $variant => $expectation) {
    $run = 'variant' . $variant . bin2hex(random_bytes(3));
    $runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
    $manager = null;
    try {
        $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', 'probe', $variant);
        $connection = $manager->connection();
        $db = $connection['db'];

        $triggerCount = (int) $db->fetchValue(
            "SELECT COUNT(*)
             FROM pg_trigger trigger_row
             JOIN pg_class table_row ON table_row.oid = trigger_row.tgrelid
             JOIN pg_namespace schema_row ON schema_row.oid = table_row.relnamespace
             WHERE schema_row.nspname = current_schema()
               AND trigger_row.tgname LIKE 'world_dirty_%'
               AND NOT trigger_row.tgisinternal",
        );
        variantCheck($failures, $variant . ' dirty trigger count', $triggerCount, $expectation['dirtyTriggers']);

        $dirtyTableExists = (bool) $db->fetchValue("SELECT to_regclass('world_dirty') IS NOT NULL");
        variantCheck($failures, $variant . ' dirty table presence', $dirtyTableExists, $expectation['dirtyTable']);

        $before = tableCounts($db, $tables);
        $mutation = $manager->mutateIndependent();
        if (!is_numeric($mutation['orderId'] ?? null)) {
            $failures[] = $variant . ' did not perform its mutation probe';
        }
        $manager->ensureClean();
        $after = tableCounts($db, $tables);
        variantCheck($failures, $variant . ' restored table counts', $after, $before);
        assertReferenceEquality($db, $tables, $variant, $failures);

        $invalidStock = (int) $db->fetchValue('SELECT COUNT(*) FROM stock_levels WHERE reserved < 0 OR reserved > on_hand');
        variantCheck($failures, $variant . ' stock invariants', $invalidStock, 0);

        foreach ($db->fetchAll('SELECT sequence_name, restart_value FROM world_reference_sequences') as $sequence) {
            $name = (string) $sequence['sequence_name'];
            if (!preg_match('/^[a-z0-9_]+$/', $name)) {
                $failures[] = $variant . ' invalid sequence name ' . $name;
                continue;
            }
            $actual = $db->fetchOne('SELECT last_value, is_called FROM ' . $name);
            $nextValue = (int) $db->fetchValue('SELECT nextval(' . var_export($name, true) . ')');
            $restartValue = (int) $sequence['restart_value'];
            variantCheck(
                $failures,
                $variant . ' sequence next-value behavior ' . $name,
                [is_array($actual) ? [(int) $actual['last_value'], (bool) $actual['is_called']] : null, $nextValue],
                [[$restartValue, false], $restartValue],
            );
        }
        echo 'PASS  ' . $variant . ' restores equivalent committed state' . "\n";
    } catch (Throwable $error) {
        $failures[] = $variant . ' failed: ' . $error->getMessage();
    } finally {
        if ($manager instanceof CrossProcessManager) {
            try {
                $manager->dropArtifacts();
            } catch (Throwable) {
            }
        }
        foreach (['.json', '.events.ndjson'] as $suffix) {
            @unlink(dirname(__DIR__) . '/runtime/' . $run . $suffix);
        }
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL  ' . $failure . "\n");
    }
    exit(1);
}

echo 'Restoration variant matrix passed' . "\n";

/** @param list<string> $tables @return array<string,int> */
function tableCounts(Kaly\Db\Database $db, array $tables): array
{
    $counts = [];
    foreach ($tables as $table) {
        $counts[$table] = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $table);
    }
    return $counts;
}

/** @param list<string> $tables @param list<string> $failures */
function assertReferenceEquality(Kaly\Db\Database $db, array $tables, string $variant, array &$failures): void
{
    foreach ($tables as $table) {
        $difference = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM (
                (SELECT * FROM ' . $table . ' EXCEPT SELECT * FROM ref_' . $table . ')
                UNION ALL
                (SELECT * FROM ref_' . $table . ' EXCEPT SELECT * FROM ' . $table . ')
            ) AS restoration_difference',
        );
        variantCheck($failures, $variant . ' exhaustive equality ' . $table, $difference, 0);
    }
}

function variantCheck(array &$failures, string $label, mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        $failures[] = $label . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual);
    }
}
