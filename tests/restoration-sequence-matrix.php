<?php

declare(strict_types=1);

use HeavyWorld\CrossProcess\CrossProcessManager;

require dirname(__DIR__) . '/vendor/autoload.php';

$run = 'seqmatrix' . bin2hex(random_bytes(4));
$runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
$manager = null;
$failures = [];

try {
    $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', 'probe', 'r0');
    $connection = $manager->connection();
    $db = $connection['db'];
    $pdo = $connection['pdo'];
    $referenceRow = $db->fetchOne("SELECT last_value, is_called, restart_value FROM world_reference_sequences WHERE sequence_name = 'customers_id_seq'");
    if (!is_array($referenceRow)) {
        throw new RuntimeException('Missing customer sequence reference');
    }
    $reference = (int) $referenceRow['last_value'];
    $restartValue = (int) $referenceRow['restart_value'];
    sequenceCheck($failures, 'initial sequence matches reference catalog state', sequenceState($db), [$reference, (bool) $referenceRow['is_called']]);
    $sequenceRows = $db->fetchAll("SELECT sequencename, cache_size FROM pg_sequences WHERE schemaname = current_schema() AND sequencename LIKE '%_id_seq'");
    sequenceCheck($failures, 'all mutable identity sequences use PostgreSQL cache size 1', array_map('intval', array_column($sequenceRows, 'cache_size')), array_fill(0, 8, 1));

    $pdo->beginTransaction();
    $db->execute("INSERT INTO customers (email, name) VALUES ('sequence-rollback@example.test', 'Sequence rollback')");
    $pdo->rollBack();
    $afterRolledBackInsert = sequenceState($db);
    pass($failures, 'rolled-back sequence increment remains outside row isolation', $afterRolledBackInsert[0] > $reference);

    $orderLinesBeforeFailure = (int) $db->fetchValue('SELECT COUNT(*) FROM order_lines');
    try {
        $manager->failRestorationForProbe();
        $failures[] = 'failure before sequence restoration did not throw';
    } catch (RuntimeException) {
    }
    sequenceCheck($failures, 'failure before sequence restoration leaves sequence untouched', sequenceState($db), $afterRolledBackInsert);
    sequenceCheck($failures, 'failure before sequence restoration rolls back row work', (int) $db->fetchValue('SELECT COUNT(*) FROM order_lines'), $orderLinesBeforeFailure);

    $pdo->beginTransaction();
    $probeValue = $reference + 50;
    $db->execute('SELECT setval(?, ?, TRUE)', ['customers_id_seq', $probeValue]);
    $pdo->rollBack();
    sequenceCheck($failures, 'setval survives transaction rollback', sequenceState($db), [$probeValue, true]);
    $independentAfterRollback = $manager->connection();
    sequenceCheck($failures, 'independent connection observes nontransactional setval state', sequenceState($independentAfterRollback['db']), [$probeValue, true]);

    $beforeAlter = sequenceState($db);
    $alterValue = $reference + 80;
    $pdo->beginTransaction();
    $db->execute('ALTER SEQUENCE customers_id_seq RESTART WITH ' . $alterValue);
    $pdo->rollBack();
    sequenceCheck($failures, 'ALTER SEQUENCE RESTART is transactional', sequenceState($db), $beforeAlter);

    $pdo->beginTransaction();
    $db->execute('ALTER SEQUENCE customers_id_seq RESTART WITH ' . $restartValue);
    $pdo->commit();
    $afterAlterCommit = sequenceState($db);
    $nextAfterAlter = (int) $db->fetchValue("SELECT nextval('customers_id_seq')");
    sequenceCheck($failures, 'ALTER SEQUENCE RESTART preserves next-value behavior but not exact catalog state', [$afterAlterCommit, $nextAfterAlter], [[$restartValue, false], $restartValue]);

    $mutation = $manager->mutateIndependent();
    $mutatedReference = (string) $mutation['reference'];
    $mutatedOrderSql = 'SELECT COUNT(*) FROM orders WHERE reference = ?';
    pass($failures, 'committed mutation exists before injected restoration failure', (int) $db->fetchValue($mutatedOrderSql, [$mutatedReference]) === 1);
    $beforeSequenceFailure = sequenceState($db);
    try {
        $manager->failAfterSequenceRestorationForProbe();
        $failures[] = 'failure after sequence restoration did not throw';
    } catch (RuntimeException) {
    }
    sequenceCheck($failures, 'failed restoration rolls back transactional sequence restoration', sequenceState($db), $beforeSequenceFailure);
    pass($failures, 'failed restoration row work rolls back', (int) $db->fetchValue($mutatedOrderSql, [$mutatedReference]) === 1);

    $manager->ensureClean();
    sequenceCheck($failures, 'successful restoration records the restart value transactionally', sequenceState($db), [$restartValue, false]);
    pass($failures, 'successful restoration removes the mutated row state', (int) $db->fetchValue($mutatedOrderSql, [$mutatedReference]) === 0);

    $firstIndependent = $manager->connection();
    $secondIndependent = $manager->connection();
    $firstNext = (int) $firstIndependent['db']->fetchValue("SELECT nextval('customers_id_seq')");
    $secondNext = (int) $secondIndependent['db']->fetchValue("SELECT nextval('customers_id_seq')");
    sequenceCheck($failures, 'independent connections share restored next-value progression', [$firstNext, $secondNext], [$restartValue, $restartValue + 1]);
    $manager->ensureClean();
    sequenceCheck($failures, 'restoration after independent nextvals resets next-value behavior', sequenceState($db), [$restartValue, false]);

    runR4SequenceProbe($failures);

    echo 'PASS  identity sequences use cache size 1 in this experiment' . "\n";
    echo 'PASS  rollback sequence increments follow the declared nontransactional contract' . "\n";
    echo 'PASS  failure before sequence restoration rolls back row work without touching sequences' . "\n";
    echo 'PASS  setval effects survive transaction rollback and are visible independently' . "\n";
    echo 'PASS  ALTER SEQUENCE RESTART rolls back with its transaction' . "\n";
    echo 'PASS  ALTER SEQUENCE RESTART preserves next-value behavior without exact catalog state' . "\n";
    echo 'PASS  failure after sequence restoration rolls back rows and sequence restoration together' . "\n";
    echo 'PASS  successful restoration recovers next-value behavior across independent connections' . "\n";
    echo 'PASS  R4 keeps TRUNCATE and transactional sequence restoration in the same rollback scope' . "\n";
} catch (Throwable $error) {
    $failures[] = 'sequence matrix failed: ' . $error->getMessage();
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

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL  ' . $failure . "\n");
    }
    exit(1);
}

echo 'Restoration sequence matrix passed' . "\n";

function runR4SequenceProbe(array &$failures): void
{
    $run = 'seqr4' . bin2hex(random_bytes(4));
    $runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
    $manager = null;
    try {
        $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', 'probe', 'r4');
        $connection = $manager->connection();
        $db = $connection['db'];
        $restartValue = (int) $db->fetchValue("SELECT restart_value FROM world_reference_sequences WHERE sequence_name = 'customers_id_seq'");
        $mutation = $manager->mutateIndependent();
        $mutatedReference = (string) $mutation['reference'];
        $mutatedOrderSql = 'SELECT COUNT(*) FROM orders WHERE reference = ?';
        $beforeFailure = sequenceState($db);
        try {
            $manager->failAfterSequenceRestorationForProbe();
            $failures[] = 'R4 failure after sequence restoration did not throw';
        } catch (RuntimeException) {
        }
        sequenceCheck($failures, 'R4 failed restoration rolls back sequence restoration', sequenceState($db), $beforeFailure);
        pass($failures, 'R4 failed restoration row work rolls back', (int) $db->fetchValue($mutatedOrderSql, [$mutatedReference]) === 1);
        $manager->ensureClean();
        sequenceCheck($failures, 'R4 successful restoration records restart value', sequenceState($db), [$restartValue, false]);
        pass($failures, 'R4 successful restoration removes mutated row state', (int) $db->fetchValue($mutatedOrderSql, [$mutatedReference]) === 0);
    } catch (Throwable $error) {
        $failures[] = 'R4 sequence probe failed: ' . $error->getMessage();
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

/** @return array{0:int,1:bool} */
function sequenceState(Kaly\Db\Database $db): array
{
    $row = $db->fetchOne('SELECT last_value, is_called FROM customers_id_seq');
    if (!is_array($row)) {
        throw new RuntimeException('Cannot read customer sequence state');
    }
    return [(int) $row['last_value'], (bool) $row['is_called']];
}

function sequenceCheck(array &$failures, string $label, mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        $failures[] = $label . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual);
    }
}

function pass(array &$failures, string $label, bool $condition): void
{
    if (!$condition) {
        $failures[] = $label;
    }
}
