<?php

declare(strict_types=1);

use HeavyWorld\CrossProcess\CrossProcessManager;

require dirname(__DIR__) . '/vendor/autoload.php';

$out = $argv[1] ?? 'runtime/restoration-concurrency-probes.json';
if (!extension_loaded('pcntl') || !function_exists('pcntl_fork')) {
    $message = "The restoration concurrency probes require the optional pcntl extension.\n";
    if (isset($argv[1])) {
        fwrite(STDERR, $message);
        exit(2);
    }
    echo 'SKIP  ' . $message;
    exit(0);
}
$failures = [];
$artifact = [
    'schemaVersion' => 1,
    'experiment' => 'cross-process-restoration-concurrency',
    'php' => PHP_VERSION,
    'postgresql' => postgresqlVersion(),
    'dependencies' => composerDependencyRevisions(),
    'probes' => [],
];

$artifact['probes']['positiveOverlap'] = [
    'r0' => positiveOverlapProbe('r0', $failures),
    'r4' => positiveOverlapProbe('r4', $failures),
];
$artifact['probes']['lockOrderInversionControl'] = lockOrderInversionControl($failures);
$artifact['probes']['newWriterBlockedDuringRestoration'] = newWriterBlockedDuringRestorationProbe($failures);
$artifact['probes']['truncateNewWriterInversionControl'] = truncateNewWriterInversionControlProbe($failures);
$artifact['probes']['dirtyMarkerContention'] = [
    'r0' => dirtyMarkerContentionProbe('r0', $failures),
    'r1' => dirtyMarkerContentionProbe('r1', $failures),
];
$artifact['probes']['statementLocking'] = [
    'delete' => statementLockingProbe('delete', $failures),
    'truncate' => statementLockingProbe('truncate', $failures),
];

if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL  ' . $failure . "\n");
    }
    exit(1);
}

echo 'PASS  synchronized writer overlap restores without deadlock' . "\n";
echo 'PASS  manual row-lock-then-advisory ordering is a reproducible deadlock hazard' . "\n";
echo 'PASS  a new cooperative writer is blocked while restoration holds its lock' . "\n";
echo 'PASS  R4 TRUNCATE/new-writer lock inversion is explicit negative evidence' . "\n";
echo 'PASS  dirty-marker contention probe completes without silent clean-world corruption' . "\n";
echo 'PASS  DELETE and TRUNCATE expose distinct PostgreSQL lock modes' . "\n";
echo 'Restoration concurrency matrix passed' . "\n";

function positiveOverlapProbe(string $variant, array &$failures): array
{
    $run = 'lockpos' . bin2hex(random_bytes(4));
    $runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
    $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', 'probe', $variant);
    $directory = dirname(__DIR__) . '/runtime/' . $run . '-signals';
    mkdir($directory, 0777, true);
    $ready = $directory . '/writer-ready';
    $writerResultFile = $directory . '/writer-result.json';

    try {
        $writerPid = forkResult(static function () use ($manager, $ready): array {
            $manager->mutateIndependentHeld(500, static function () use ($ready): void {
                touch($ready);
            });
            return ['outcome' => 'committed'];
        }, $writerResultFile);
        waitForFile($ready, 5.0);
        $restoreStart = microtime(true);
        $restored = $manager->ensureClean();
        $restoreMs = (microtime(true) - $restoreStart) * 1000;
        waitChild($writerPid);
        $writer = readResult($writerResultFile);
        $state = $manager->state();
        $expectedCounts = [
            'categories' => 1,
            'products' => 2,
            'warehouses' => 1,
            'stock_levels' => 2,
            'customers' => 1,
            'orders' => 1,
            'order_lines' => 1,
            'stock_movements' => 3,
            'payments' => 0,
        ];
        if (($writer['outcome'] ?? null) !== 'committed') {
            $failures[] = 'positive overlap writer failed: ' . json_encode($writer);
        }
        if (($restored['restored'] ?? false) !== true || $state['counts'] !== $expectedCounts) {
            $failures[] = 'positive overlap did not restore the reference world';
        }
        return [
            'variant' => $variant,
            'writer' => $writer,
            'restored' => $restored,
            'restorationMs' => round($restoreMs, 3),
            'countsAfter' => $state['counts'],
        ];
    } finally {
        cleanupProbe($manager, $run, $directory);
    }
}

function lockOrderInversionControl(array &$failures): array
{
    $run = 'lockinv' . bin2hex(random_bytes(4));
    $runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
    $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', 'probe', 'r0');
    $directory = dirname(__DIR__) . '/runtime/' . $run . '-signals';
    mkdir($directory, 0777, true);
    $writerRowReady = $directory . '/writer-row-ready';
    $restorerLockReady = $directory . '/restorer-lock-ready';
    $writerResultFile = $directory . '/writer-result.json';
    $restorerResultFile = $directory . '/restorer-result.json';

    try {
        $writerPid = forkResult(static function () use ($manager, $writerRowReady, $restorerLockReady): array {
            $connection = $manager->connection();
            $pdo = $connection['pdo'];
            $pdo->beginTransaction();
            $pdo->query('SELECT * FROM stock_levels WHERE product_id = 1 AND warehouse_id = 1 FOR UPDATE');
            touch($writerRowReady);
            waitForFile($restorerLockReady, 5.0);
            $pdo->query('SELECT pg_advisory_xact_lock_shared(hashtext(current_schema())::bigint)');
            $pdo->commit();
            return ['outcome' => 'writer-completed'];
        }, $writerResultFile);
        waitForFile($writerRowReady, 5.0);
        $restorerPid = forkResult(static function () use ($manager, $restorerLockReady): array {
            $connection = $manager->connection();
            $pdo = $connection['pdo'];
            $pdo->beginTransaction();
            $pdo->query('SELECT pg_advisory_xact_lock(hashtext(current_schema())::bigint)');
            touch($restorerLockReady);
            $pdo->query('SELECT * FROM stock_levels WHERE product_id = 1 AND warehouse_id = 1 FOR UPDATE');
            $pdo->commit();
            return ['outcome' => 'restorer-completed'];
        }, $restorerResultFile);
        waitChild($writerPid);
        waitChild($restorerPid);
        $writer = readResult($writerResultFile);
        $restorer = readResult($restorerResultFile);
        $deadlocks = count(array_filter([$writer, $restorer], static fn (array $result): bool => ($result['sqlstate'] ?? null) === '40P01'));
        if ($deadlocks !== 1) {
            $failures[] = 'lock inversion control expected exactly one PostgreSQL deadlock, got ' . json_encode([$writer, $restorer]);
        }
        return [
            'writer' => $writer,
            'restorer' => $restorer,
            'deadlockCount' => $deadlocks,
        ];
    } finally {
        cleanupProbe($manager, $run, $directory);
    }
}


function newWriterBlockedDuringRestorationProbe(array &$failures): array
{
    $run = 'locknew' . bin2hex(random_bytes(4));
    $runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
    $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', 'probe', 'r0');
    $directory = dirname(__DIR__) . '/runtime/' . $run . '-signals';
    mkdir($directory, 0777, true);
    $restorerReady = $directory . '/restorer-ready';
    $writerBackendFile = $directory . '/writer-backend-pid';
    $writerResultFile = $directory . '/writer-result.json';
    $restorerResultFile = $directory . '/restorer-result.json';

    try {
        $initialConnection = $manager->connection();
        $referenceCustomers = (int) $initialConnection['db']->fetchValue('SELECT COUNT(*) FROM customers');
        unset($initialConnection);
        $restorerPid = forkResult(static function () use ($manager, $restorerReady): array {
            $connection = $manager->connection();
            $pdo = $connection['pdo'];
            $pdo->beginTransaction();
            $pdo->query('SELECT pg_advisory_xact_lock(hashtext(current_schema())::bigint)');
            touch($restorerReady);
            usleep(300000);
            $pdo->commit();
            return ['outcome' => 'restoration-lock-released'];
        }, $restorerResultFile);
        waitForFile($restorerReady, 5.0);
        $writerPid = forkResult(static function () use ($manager, $writerBackendFile): array {
            $connection = $manager->connection();
            $pdo = $connection['pdo'];
            $backendStatement = $pdo->query('SELECT pg_backend_pid()');
            if ($backendStatement === false) {
                throw new RuntimeException('Cannot read new writer backend pid');
            }
            file_put_contents($writerBackendFile, (string) $backendStatement->fetchColumn());
            $start = microtime(true);
            $transactions = $connection['transactions'];
            $transactions->begin();
            try {
                $email = 'blocked-' . bin2hex(random_bytes(5)) . '@example.test';
                $connection['db']->execute('INSERT INTO customers (email, name) VALUES (?, ?)', [$email, 'Blocked writer']);
                $transactions->commit();
            } catch (Throwable $error) {
                if ($transactions->depth() > 0) {
                    $transactions->rollBack();
                }
                throw $error;
            }
            return ['outcome' => 'writer-committed', 'writerMs' => round((microtime(true) - $start) * 1000, 3)];
        }, $writerResultFile);
        waitForFile($writerBackendFile, 5.0);
        usleep(100000);
        $writerBackendPid = (int) trim((string) file_get_contents($writerBackendFile));
        $observation = backendObservation($manager, $writerBackendPid);
        $parentConnection = $manager->connection();
        $blockedCustomers = (int) $parentConnection['db']->fetchValue('SELECT COUNT(*) FROM customers');
        waitChild($writerPid);
        waitChild($restorerPid);
        $writer = readResult($writerResultFile);
        $restorer = readResult($restorerResultFile);
        $customersAfterRelease = (int) $parentConnection['db']->fetchValue('SELECT COUNT(*) FROM customers');
        if (($writer['outcome'] ?? null) !== 'writer-committed' || ($restorer['outcome'] ?? null) !== 'restoration-lock-released') {
            $failures[] = 'new-writer blocking probe failed: ' . json_encode([$writer, $restorer]);
        }
        if ($blockedCustomers !== $referenceCustomers || $customersAfterRelease !== $referenceCustomers + 1) {
            $failures[] = 'new-writer blocking probe row visibility mismatch: ' . json_encode([$referenceCustomers, $blockedCustomers, $customersAfterRelease]);
        }
        $manager->ensureClean();
        return [
            'writer' => $writer,
            'restorer' => $restorer,
            'writerObservation100Ms' => $observation,
            'customersBefore' => $referenceCustomers,
            'customersWhileBlocked' => $blockedCustomers,
            'customersAfterLockRelease' => $customersAfterRelease,
        ];
    } finally {
        cleanupProbe($manager, $run, $directory);
    }
}


function truncateNewWriterInversionControlProbe(array &$failures): array
{
    $run = 'locktrr4' . bin2hex(random_bytes(3));
    $runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
    $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', 'probe', 'r4');
    $directory = dirname(__DIR__) . '/runtime/' . $run . '-signals';
    mkdir($directory, 0777, true);
    $restorerReady = $directory . '/restorer-ready';
    $writerStarted = $directory . '/writer-started';
    $writerBlocked = $directory . '/writer-blocked';
    $writerBackendFile = $directory . '/writer-backend-pid';
    $writerResultFile = $directory . '/writer-result.json';
    $restorerResultFile = $directory . '/restorer-result.json';
    $truncateTables = 'categories, products, warehouses, stock_levels, customers, orders, order_lines, stock_movements, payments';

    try {
        $restorerPid = forkResult(static function () use ($restorerReady, $writerBlocked, $manager, $truncateTables): array {
            $connection = $manager->connection();
            $pdo = $connection['pdo'];
            $pdo->beginTransaction();
            $pdo->query('SELECT pg_advisory_xact_lock(hashtext(current_schema())::bigint)');
            touch($restorerReady);
            waitForFile($writerBlocked, 5.0);
            $pdo->exec('TRUNCATE ' . $truncateTables . ' RESTART IDENTITY');
            $pdo->commit();
            return ['outcome' => 'restorer-truncated'];
        }, $restorerResultFile);
        waitForFile($restorerReady, 5.0);
        $writerPid = forkResult(static function () use ($manager, $writerBackendFile, $writerStarted): array {
            $connection = $manager->connection();
            $pdo = $connection['pdo'];
            $backendStatement = $pdo->query('SELECT pg_backend_pid()');
            if ($backendStatement === false) {
                throw new RuntimeException('Cannot read inversion writer backend pid');
            }
            file_put_contents($writerBackendFile, (string) $backendStatement->fetchColumn());
            $pdo->beginTransaction();
            touch($writerStarted);
            $email = 'truncate-inversion-' . bin2hex(random_bytes(4)) . '@example.test';
            $connection['db']->execute('INSERT INTO customers (email, name) VALUES (?, ?)', [$email, 'TRUNCATE inversion writer']);
            $pdo->commit();
            return ['outcome' => 'writer-completed'];
        }, $writerResultFile);
        waitForFile($writerStarted, 5.0);
        $writerBackendPid = (int) trim((string) file_get_contents($writerBackendFile));
        $observation = waitForBackendWait($manager, $writerBackendPid, 'advisory', 5.0);
        touch($writerBlocked);
        waitChild($writerPid);
        waitChild($restorerPid);
        $writer = readResult($writerResultFile);
        $restorer = readResult($restorerResultFile);
        $deadlocks = count(array_filter([$writer, $restorer], static fn (array $result): bool => ($result['sqlstate'] ?? null) === '40P01'));
        $successes = count(array_filter([$writer, $restorer], static fn (array $result): bool => in_array($result['outcome'] ?? null, ['writer-completed', 'restorer-truncated'], true)));
        if ($deadlocks !== 1 || $successes !== 1) {
            $failures[] = 'TRUNCATE/new-writer inversion expected one deadlock and one survivor, got ' . json_encode([$writer, $restorer]);
        }
        return [
            'writer' => $writer,
            'restorer' => $restorer,
            'deadlockCount' => $deadlocks,
            'writerObservationWhenBlocked' => $observation,
        ];
    } finally {
        cleanupProbe($manager, $run, $directory);
    }
}

/** @return array<string,mixed> */
function waitForBackendWait(CrossProcessManager $manager, int $backendPid, string $waitEvent, float $timeoutSeconds): array
{
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        $observation = backendObservation($manager, $backendPid);
        $activity = $observation['activity'] ?? null;
        if (is_array($activity) && ($activity['wait_event'] ?? null) === $waitEvent) {
            return $observation;
        }
        usleep(10000);
    } while (microtime(true) <= $deadline);
    throw new RuntimeException('Timed out waiting for backend wait event ' . $waitEvent);
}

function dirtyMarkerContentionProbe(string $variant, array &$failures): array
{
    $run = 'lockdirty' . $variant . bin2hex(random_bytes(3));
    $runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
    $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', 'probe', $variant);
    $rounds = [];

    try {
        for ($round = 1; $round <= 3; $round++) {
            $directory = dirname(__DIR__) . '/runtime/' . $run . '-signals-' . $round;
            mkdir($directory, 0777, true);
            $firstReady = $directory . '/first-ready';
            $firstResultFile = $directory . '/first-result.json';
            $secondResultFile = $directory . '/second-result.json';
            $secondBackendFile = $directory . '/second-backend-pid';
            $firstPid = forkResult(static function () use ($manager, $firstReady): array {
                $manager->mutateIndependentHeld(500, static function () use ($firstReady): void {
                    touch($firstReady);
                });
                return ['outcome' => 'first-committed'];
            }, $firstResultFile);
            waitForFile($firstReady, 5.0);
            $secondPid = forkResult(static function () use ($manager, $secondBackendFile): array {
                $connection = $manager->connection();
                $pdo = $connection['pdo'];
                $backendStatement = $pdo->query('SELECT pg_backend_pid()');
                if ($backendStatement === false) {
                    throw new RuntimeException('Cannot read second writer backend pid');
                }
                file_put_contents($secondBackendFile, (string) $backendStatement->fetchColumn());
                $start = microtime(true);
                $transactions = $connection['transactions'];
                $transactions->begin();
                try {
                    $email = 'contention-' . bin2hex(random_bytes(5)) . '@example.test';
                    $connection['db']->execute('INSERT INTO customers (email, name) VALUES (?, ?)', [$email, 'Contention writer']);
                    $transactions->commit();
                } catch (Throwable $error) {
                    if ($transactions->depth() > 0) {
                        $transactions->rollBack();
                    }
                    throw $error;
                }
                return ['outcome' => 'second-committed', 'writerMs' => round((microtime(true) - $start) * 1000, 3)];
            }, $secondResultFile);
            waitForFile($secondBackendFile, 5.0);
            usleep(30000);
            $secondBackendPid = (int) trim((string) file_get_contents($secondBackendFile));
            $observation = backendObservation($manager, $secondBackendPid);
            waitChild($secondPid);
            waitChild($firstPid);
            $first = readResult($firstResultFile);
            $second = readResult($secondResultFile);
            $state = $manager->state();
            if (!str_starts_with((string) ($first['outcome'] ?? ''), 'first-') || !str_starts_with((string) ($second['outcome'] ?? ''), 'second-')) {
                $failures[] = 'dirty-marker contention round failed: ' . json_encode([$first, $second]);
            }
            if ($variant !== 'r1' && $state['dirty'] !== true) {
                $failures[] = 'dirty-marker contention ended without a dirty marker in ' . $variant;
            }
            $secondWriterMs = is_numeric($second['writerMs'] ?? null) ? (float) $second['writerMs'] : 0.0;
            $rounds[] = [
                'round' => $round,
                'secondWriterMs' => round($secondWriterMs, 3),
                'secondWriterObservation30Ms' => $observation,
                'first' => $first,
                'second' => $second,
                'dirtyAfterCommit' => $state['dirty'],
            ];
            $manager->ensureClean();
            cleanupDirectory($directory);
        }
        return [
            'variant' => $variant,
            'secondWriterMsMedian' => round(median(array_map(static fn (array $round): float => $round['secondWriterMs'], $rounds)), 3),
            'rounds' => $rounds,
        ];
    } finally {
        cleanupProbe($manager, $run, null);
    }
}


/** @return array<string,mixed> */
function backendObservation(CrossProcessManager $manager, int $backendPid): array
{
    $connection = $manager->connection();
    $activity = $connection['db']->fetchOne(
        'SELECT state, wait_event_type, wait_event FROM pg_stat_activity WHERE pid = ?',
        [$backendPid],
    );
    $locks = $connection['db']->fetchAll(
        'SELECT locktype, mode, granted FROM pg_locks WHERE pid = ? ORDER BY locktype, mode',
        [$backendPid],
    );
    return [
        'backendPid' => $backendPid,
        'activity' => is_array($activity) ? $activity : null,
        'locks' => $locks,
    ];
}

function statementLockingProbe(string $mode, array &$failures): array
{
    $run = 'lockstmt' . $mode . bin2hex(random_bytes(3));
    $runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
    $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', 'probe', 'r0');
    $directory = dirname(__DIR__) . '/runtime/' . $run . '-signals';
    mkdir($directory, 0777, true);
    $ready = $directory . '/statement-ready';
    $backendFile = $directory . '/backend-pid';
    $resultFile = $directory . '/statement-result.json';

    try {
        $pid = forkResult(static function () use ($manager, $mode, $ready, $backendFile): array {
            $connection = $manager->connection();
            $pdo = $connection['pdo'];
            $pdo->beginTransaction();
            if ($mode === 'delete') {
                $pdo->exec('DELETE FROM stock_levels');
            } else {
                $pdo->exec('TRUNCATE payments, stock_movements, order_lines, stock_levels, orders, customers, products, warehouses, categories RESTART IDENTITY');
            }
            $backendStatement = $pdo->query('SELECT pg_backend_pid()');
            if ($backendStatement === false) {
                throw new RuntimeException('Cannot read PostgreSQL backend pid');
            }
            file_put_contents($backendFile, (string) $backendStatement->fetchColumn());
            touch($ready);
            usleep(500000);
            $pdo->rollBack();
            return ['outcome' => $mode . '-rolled-back'];
        }, $resultFile);
        waitForFile($ready, 5.0);
        $backendPid = (int) trim((string) file_get_contents($backendFile));
        $connection = $manager->connection();
        $locks = $connection['db']->fetchAll(
            'SELECT lock_row.mode
             FROM pg_locks lock_row
             JOIN pg_class table_row ON table_row.oid = lock_row.relation
             JOIN pg_namespace schema_row ON schema_row.oid = table_row.relnamespace
             WHERE lock_row.pid = ?
               AND table_row.relname = ?
               AND schema_row.nspname = current_schema()
             ORDER BY lock_row.mode',
            [$backendPid, 'stock_levels'],
        );
        $modes = array_map(static fn (array $row): string => (string) $row['mode'], $locks);
        if ($mode === 'delete' && (!in_array('RowExclusiveLock', $modes, true) || in_array('AccessExclusiveLock', $modes, true))) {
            $failures[] = 'delete lock modes are not row-exclusive non-exclusive locks: ' . json_encode($modes);
        }
        if ($mode === 'truncate' && !in_array('AccessExclusiveLock', $modes, true)) {
            $failures[] = 'truncate lock modes do not include AccessExclusiveLock: ' . json_encode($modes);
        }
        waitChild($pid);
        return [
            'mode' => $mode,
            'lockModes' => $modes,
            'result' => readResult($resultFile),
        ];
    } finally {
        cleanupProbe($manager, $run, $directory);
    }
}

function forkResult(callable $work, string $resultFile): int
{
    $pid = pcntl_fork();
    if ($pid < 0) {
        throw new RuntimeException('pcntl_fork failed');
    }
    if ($pid === 0) {
        try {
            $result = $work();
            if (!is_array($result)) {
                $result = ['outcome' => 'invalid-result'];
            }
        } catch (Throwable $error) {
            $result = [
                'outcome' => 'error',
                'class' => $error::class,
                'message' => $error->getMessage(),
                'sqlstate' => $error instanceof PDOException ? (string) $error->errorInfo[0] : null,
            ];
        }
        file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
        exit(0);
    }
    return $pid;
}

function waitForFile(string $file, float $timeoutSeconds): void
{
    $deadline = microtime(true) + $timeoutSeconds;
    while (!is_file($file)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Timed out waiting for synchronization file ' . $file);
        }
        usleep(10000);
    }
}

function waitChild(int $pid): void
{
    $status = 0;
    pcntl_waitpid($pid, $status);
    if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
        throw new RuntimeException('Probe child exited abnormally');
    }
}

/** @return array<string,mixed> */
function readResult(string $file): array
{
    if (!is_file($file)) {
        return ['outcome' => 'missing-result'];
    }
    $result = json_decode((string) file_get_contents($file), true);
    if (!is_array($result)) {
        return ['outcome' => 'invalid-result'];
    }
    /** @var array<string,mixed> $result */
    return $result;
}

function cleanupProbe(CrossProcessManager $manager, string $run, ?string $directory): void
{
    try {
        $manager->dropArtifacts();
    } catch (Throwable) {
    }
    foreach (['.json', '.events.ndjson'] as $suffix) {
        @unlink(dirname(__DIR__) . '/runtime/' . $run . $suffix);
    }
    if ($directory !== null) {
        cleanupDirectory($directory);
    }
}

function cleanupDirectory(string $directory): void
{
    foreach (glob($directory . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($directory);
}


function postgresqlVersion(): string
{
    $pdo = new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $statement = $pdo->query('SHOW server_version');
    if ($statement === false) {
        throw new RuntimeException('Cannot read PostgreSQL version');
    }
    return (string) $statement->fetchColumn();
}

/** @return array<string,array{version:string,reference:string}> */
function composerDependencyRevisions(): array
{
    $lock = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $result = [];
    foreach (['lekoala/kaly-db', 'lekoala/kaly-tests', 'lekoala/kaly-mago', 'carthage-software/mago'] as $name) {
        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $lock[$section] ?? [];
            if (!is_array($packages)) {
                continue;
            }
            foreach ($packages as $package) {
                if (($package['name'] ?? null) === $name) {
                    $result[$name] = [
                        'version' => (string) ($package['version'] ?? 'unknown'),
                        'reference' => (string) ($package['source']['reference'] ?? 'unknown'),
                    ];
                    continue 3;
                }
            }
        }
    }
    return $result;
}

/** @param list<float> $values */
function median(array $values): float
{
    sort($values);
    $middle = intdiv(count($values), 2);
    return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}
