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
    $referenceRow = $db->fetchOne("SELECT last_value, is_called FROM world_reference_sequences WHERE sequence_name = 'customers_id_seq'");
    if (!is_array($referenceRow)) {
        throw new RuntimeException('Missing customer sequence reference');
    }
    $reference = (int) $referenceRow['last_value'];
    sequenceCheck($failures, 'initial sequence matches reference', sequenceState($db), [$reference, true]);
    $cacheSize = (int) $db->fetchValue("SELECT cache_size FROM pg_sequences WHERE schemaname = current_schema() AND sequencename = 'customers_id_seq'");
    sequenceCheck($failures, 'customer identity sequence uses PostgreSQL cache size 1', $cacheSize, 1);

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

    $behaviorRestart = $reference + 1;
    $pdo->beginTransaction();
    $db->execute('ALTER SEQUENCE customers_id_seq RESTART WITH ' . $behaviorRestart);
    $pdo->commit();
    $afterAlterCommit = sequenceState($db);
    $nextAfterAlter = (int) $db->fetchValue("SELECT nextval('customers_id_seq')");
    sequenceCheck($failures, 'ALTER SEQUENCE RESTART preserves next-value behavior but not exact catalog state', [$afterAlterCommit, $nextAfterAlter], [[$behaviorRestart, false], $behaviorRestart]);

    $db->fetchValue("SELECT nextval('customers_id_seq')");
    $beforeSequenceFailure = sequenceState($db);
    $mutation = $manager->mutateIndependent();
    $mutatedReference = (string) $mutation['reference'];
    $mutatedOrderSql = 'SELECT COUNT(*) FROM orders WHERE reference = ?';
    pass($failures, 'committed mutation exists before injected restoration failure', (int) $db->fetchValue($mutatedOrderSql, [$mutatedReference]) === 1);
    try {
        $manager->failAfterSequenceRestorationForProbe();
        $failures[] = 'failure after sequence restoration did not throw';
    } catch (RuntimeException) {
    }
    $afterSequenceFailure = sequenceState($db);
    pass($failures, 'setval effect survives failed restoration rollback', $afterSequenceFailure === [$reference, true] && $afterSequenceFailure !== $beforeSequenceFailure);
    pass($failures, 'failed restoration row work rolls back', (int) $db->fetchValue($mutatedOrderSql, [$mutatedReference]) === 1);

    $manager->ensureClean();
    sequenceCheck($failures, 'successful restoration recovers reference sequence state', sequenceState($db), [$reference, true]);
    pass($failures, 'successful restoration removes the mutated row state', (int) $db->fetchValue($mutatedOrderSql, [$mutatedReference]) === 0);

    $firstIndependent = $manager->connection();
    $secondIndependent = $manager->connection();
    $firstNext = (int) $firstIndependent['db']->fetchValue("SELECT nextval('customers_id_seq')");
    $secondNext = (int) $secondIndependent['db']->fetchValue("SELECT nextval('customers_id_seq')");
    sequenceCheck($failures, 'independent connections share sequence progression', [$firstNext, $secondNext], [$reference + 1, $reference + 2]);
    $manager->ensureClean();
    sequenceCheck($failures, 'restoration after independent nextvals resets behavior state', sequenceState($db), [$reference, true]);

    echo 'PASS  identity sequences use cache size 1 in this experiment' . "\n";
    echo 'PASS  rollback sequence increments follow the declared nontransactional contract' . "\n";
    echo 'PASS  failure before sequence restoration rolls back row work without touching sequences' . "\n";
    echo 'PASS  setval effects survive transaction rollback and are visible independently' . "\n";
    echo 'PASS  ALTER SEQUENCE RESTART rolls back with its transaction' . "\n";
    echo 'PASS  ALTER SEQUENCE RESTART can preserve next-value behavior but not exact last_value/is_called state' . "\n";
    echo 'PASS  failed restoration after setval leaves reset sequences while restoration row work rolls back' . "\n";
    echo 'PASS  successful restoration recovers sequence behavior across independent connections' . "\n";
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
