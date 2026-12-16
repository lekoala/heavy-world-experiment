<?php

declare(strict_types=1);

use HeavyWorld\Domain\CustomerRegistry;
use HeavyWorld\Domain\Inventory;
use HeavyWorld\Domain\OrderService;
use HeavyWorld\Domain\ProductCatalog;
use HeavyWorld\Domain\TransactionBoundary;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;

require dirname(__DIR__) . '/vendor/autoload.php';

$out = $argv[1] ?? null;
$failures = [];
$artifact = [
    'schemaVersion' => 1,
    'experiment' => 'transaction-cost-correctness',
    'checks' => [],
];

try {
    $artifact['checks']['functionalEquivalence'] = functionalEquivalenceCheck($failures);
    $artifact['checks']['atomicFailureMatrix'] = atomicFailureMatrix($failures);
    $artifact['checks']['instrumentationCanary'] = instrumentationCanary($failures);
    $artifact['checks']['savepointRecovery'] = savepointRecoveryMatrix($failures);
    $artifact['checks']['catalogImportFailureModes'] = catalogImportFailureModes($failures);
    $artifact['checks']['resumableImport'] = resumableImportCheck($failures);
    $artifact['checks']['concurrentReservations'] = concurrentReservationCheck($failures);
    $artifact['checks']['stockLockWait'] = stockLockWaitCheck($failures);
} catch (Throwable $error) {
    $failures[] = 'transaction-cost matrix failed: ' . $error->getMessage();
}

if ($out !== null) {
    if (!is_dir(dirname($out))) {
        mkdir(dirname($out), 0777, true);
    }
    file_put_contents($out, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL  ' . $failure . "\n");
    }
    exit(1);
}

echo "PASS  T1/T2/T3 preserve equivalent successful order workflow state\n";
echo "PASS  invalid multi-line orders roll back inventory, lines and order state in all variants\n";
echo "PASS  transaction-control instrumentation observes expected T1/T2/T3 structural differences\n";
echo "PASS  savepoint-independent recovery is necessary only for intentional inner-error recovery contracts\n";
echo "PASS  catalog import failure modes preserve their explicitly different guarantees\n";
echo "PASS  resumable import retry is idempotent after interruption\n";
echo "PASS  concurrent stock reservations preserve availability invariants\n";
echo "PASS  stock reservation waits behind a conflicting row lock without corrupting availability\n";
echo "Transaction cost matrix passed\n";

/** @return array<string,mixed> */
function functionalEquivalenceCheck(array &$failures): array
{
    $states = [];
    foreach (['t1', 't2', 't3'] as $variant) {
        [$schema, $services] = world($variant);
        try {
            $lines = [
                ['productId' => 1, 'warehouseId' => 1, 'quantity' => 1],
                ['productId' => 2, 'warehouseId' => 1, 'quantity' => 2],
            ];
            $first = $services['orders']->placeOrder('tc-matrix-first', 1, $lines);
            $services['orders']->cancelOrder($first);
            $second = $services['orders']->placeOrder('tc-matrix-second', 1, [
                ['productId' => 1, 'warehouseId' => 1, 'quantity' => 1],
            ]);
            $services['orders']->confirmPayment($second);
            $services['catalog']->deactivateProduct(2);
            $states[$variant] = state($schema);
        } finally {
            $schema->drop();
        }
    }
    check($failures, 'T2 successful workflow state equals T1', $states['t2'], $states['t1']);
    check($failures, 'T3 successful workflow state equals T1', $states['t3'], $states['t1']);
    return $states;
}

/** @return array<string,mixed> */
function atomicFailureMatrix(array &$failures): array
{
    $results = [];
    foreach (['t1', 't2', 't3'] as $variant) {
        [$schema, $services] = world($variant);
        try {
            $before = state($schema);
            $reference = 'tc-invalid-' . $variant;
            try {
                $services['orders']->placeOrder($reference, 1, [
                    ['productId' => 1, 'warehouseId' => 1, 'quantity' => 1],
                    ['productId' => 999, 'warehouseId' => 1, 'quantity' => 1],
                ]);
                $failures[] = $variant . ' invalid multi-line order unexpectedly succeeded';
            } catch (RuntimeException $error) {
                $results[$variant]['invalidOrderError'] = $error->getMessage();
            }
            check($failures, $variant . ' invalid multi-line order leaves no partial writes', state($schema), $before);
            check($failures, $variant . ' invalid order reference is absent', (int) $schema->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', [$reference]), 0);

            try {
                $services['orders']->placeOrder('tc-empty-' . $variant, 1, []);
                $failures[] = $variant . ' empty order unexpectedly succeeded';
            } catch (RuntimeException) {
                $results[$variant]['emptyOrderRejected'] = true;
            }
            check($failures, $variant . ' business validation failure leaves state unchanged', state($schema), $before);

            try {
                $services['inventory']->reserveStock(1, 1, 0, 'tc-zero-' . $variant);
                $failures[] = $variant . ' zero reservation unexpectedly succeeded';
            } catch (RuntimeException) {
                $results[$variant]['zeroReservationRejected'] = true;
            }
            check($failures, $variant . ' zero reservation leaves state unchanged', state($schema), $before);

            try {
                $services['inventory']->releaseStock(1, 1, 0, 'tc-zero-release-' . $variant);
                $failures[] = $variant . ' zero release unexpectedly succeeded';
            } catch (RuntimeException) {
                $results[$variant]['zeroReleaseRejected'] = true;
            }
            check($failures, $variant . ' zero release leaves state unchanged', state($schema), $before);

            try {
                $services['inventory']->transferStock(1, 1, 999, 1, 'tc-broken-transfer-' . $variant);
                $failures[] = $variant . ' transfer to a missing warehouse unexpectedly succeeded';
            } catch (Throwable) {
                $results[$variant]['missingWarehouseTransferRejected'] = true;
            }
            check($failures, $variant . ' failed multi-statement transfer leaves source stock unchanged', state($schema), $before);

            $duplicateReference = 'tc-duplicate-' . $variant;
            $services['orders']->placeOrder($duplicateReference, 1, [['productId' => 1, 'warehouseId' => 1, 'quantity' => 1]]);
            $afterFirst = state($schema);
            try {
                $services['orders']->placeOrder($duplicateReference, 1, [['productId' => 1, 'warehouseId' => 1, 'quantity' => 1]]);
                $failures[] = $variant . ' duplicate order reference unexpectedly succeeded';
            } catch (Throwable $error) {
                $results[$variant]['duplicateError'] = $error instanceof PDOException ? (string) $error->errorInfo[0] : $error::class;
            }
            check($failures, $variant . ' PostgreSQL constraint failure leaves state unchanged', state($schema), $afterFirst);
        } finally {
            $schema->drop();
        }
    }
    return $results;
}

/** @return array<string,mixed> */
function instrumentationCanary(array &$failures): array
{
    $results = [];
    foreach (['t1', 't2', 't3'] as $variant) {
        $recorder = new TransactionTaxRecorder();
        $schema = TransactionCostSchema::create('tc_i_canary_' . $variant . '_' . bin2hex(random_bytes(3)), $recorder);
        try {
            seed($schema, $schema->services($variant));
            $services = $schema->services($variant);
            $recorder->reset();
            $recorder->withOrigin('business', static function () use ($services): void {
                $services['orders']->placeOrder('tc-canary-' . bin2hex(random_bytes(3)), 1, [
                    ['productId' => 1, 'warehouseId' => 1, 'quantity' => 1],
                    ['productId' => 2, 'warehouseId' => 1, 'quantity' => 1],
                ]);
            });
            $placeTax = $recorder->export()['categories'];
            $recorder->reset();
            $recorder->withOrigin('business', static function () use ($services): void {
                $services['inventory']->reserveStock(1, 1, 1, 'tc-canary-independent');
            });
            $reserveTax = $recorder->export()['categories'];
            $results[$variant] = ['placeOrder' => $placeTax, 'independentReserve' => $reserveTax];
        } finally {
            $schema->drop();
        }
    }
    check($failures, 'T1 order place emits one outer transaction and two inventory savepoint scopes', $results['t1']['placeOrder'], ['BEGIN' => 1, 'SAVEPOINT' => 2, 'RELEASE SAVEPOINT' => 2, 'COMMIT' => 1]);
    check($failures, 'T2 order place emits one outer transaction without savepoints', $results['t2']['placeOrder'], ['BEGIN' => 1, 'COMMIT' => 1]);
    check($failures, 'T3 order place emits one outer transaction without savepoints', $results['t3']['placeOrder'], ['BEGIN' => 1, 'COMMIT' => 1]);
    check($failures, 'T1 independent reserve uses explicit transaction control', ($results['t1']['independentReserve']['BEGIN'] ?? 0) + ($results['t1']['independentReserve']['COMMIT'] ?? 0), 2);
    check($failures, 'T2 independent reserve uses explicit transaction control', ($results['t2']['independentReserve']['BEGIN'] ?? 0) + ($results['t2']['independentReserve']['COMMIT'] ?? 0), 2);
    check($failures, 'T3 independent single-statement reserve uses no explicit transaction control', $results['t3']['independentReserve'], []);
    return $results;
}

/** @return array<string,mixed> */
function savepointRecoveryMatrix(array &$failures): array
{
    $results = [];
    foreach (['t1', 't2', 't3'] as $variant) {
        [$schema, $services] = world($variant);
        try {
            $duplicateSku = (string) $schema->db->fetchValue('SELECT sku FROM products ORDER BY id LIMIT 1');
            $recoverySku = 'tc-recovery-' . $variant . '-' . bin2hex(random_bytes(3));
            $innerSqlstate = null;
            $outerError = null;
            $schema->transactions->begin();
            try {
                try {
                    $services['catalog']->createProduct($duplicateSku, 'Duplicate recovery probe', 1, 100);
                } catch (Throwable $error) {
                    $innerSqlstate = $error instanceof PDOException ? (string) $error->errorInfo[0] : $error::class;
                }
                $services['catalog']->createProduct($recoverySku, 'Recovered product', 1, 100);
                if ($schema->transactions->depth() > 0) {
                    $schema->transactions->commit();
                }
            } catch (Throwable $error) {
                $outerError = $error->getMessage();
                if ($schema->transactions->depth() > 0) {
                    try {
                        $schema->transactions->rollBack();
                    } catch (Throwable) {
                    }
                }
            }
            $exists = (int) $schema->db->fetchValue('SELECT COUNT(*) FROM products WHERE sku = ?', [$recoverySku]) === 1;

            $businessSku = 'tc-business-recovery-' . $variant . '-' . bin2hex(random_bytes(3));
            $businessError = null;
            $schema->transactions->begin();
            try {
                try {
                    $services['catalog']->createProduct($businessSku . ':invalid', 'Invalid priced product', 1, -1);
                } catch (RuntimeException) {
                }
                $services['catalog']->createProduct($businessSku, 'Business-recovered product', 1, 100);
                if ($schema->transactions->depth() > 0) {
                    $schema->transactions->commit();
                }
            } catch (Throwable $error) {
                $businessError = $error->getMessage();
                if ($schema->transactions->depth() > 0) {
                    try {
                        $schema->transactions->rollBack();
                    } catch (Throwable) {
                    }
                }
            }
            $businessExists = (int) $schema->db->fetchValue('SELECT COUNT(*) FROM products WHERE sku = ?', [$businessSku]) === 1;
            $results[$variant] = [
                'innerSqlstate' => $innerSqlstate,
                'outerError' => $outerError,
                'recoveryProductExists' => $exists,
                'businessValidationError' => $businessError,
                'businessValidationRecoveryExists' => $businessExists,
            ];
        } finally {
            if ($schema->transactions->depth() > 0) {
                try {
                    $schema->transactions->rollBack();
                } catch (Throwable) {
                }
            }
            $schema->drop();
        }
    }
    check($failures, 'T1 duplicate violation can be recovered inside an outer operation', [$results['t1']['innerSqlstate'], $results['t1']['outerError'], $results['t1']['recoveryProductExists']], ['23505', null, true]);
    check($failures, 'T2 cannot recover an aborted inner statement without a savepoint', [$results['t2']['innerSqlstate'], $results['t2']['outerError'] !== null, $results['t2']['recoveryProductExists']], ['23505', true, false]);
    check($failures, 'T3 cannot recover an aborted single statement without a savepoint', [$results['t3']['innerSqlstate'], $results['t3']['outerError'] !== null, $results['t3']['recoveryProductExists']], ['23505', true, false]);
    foreach (['t1', 't2', 't3'] as $variant) {
        check($failures, $variant . ' can continue after a pre-write business validation exception is intentionally caught', [$results[$variant]['businessValidationError'], $results[$variant]['businessValidationRecoveryExists']], [null, true]);
    }
    return $results;
}

/** @return array<string,mixed> */
function catalogImportFailureModes(array &$failures): array
{
    [$schema] = world('t2');
    try {
        $categoryId = (int) $schema->db->fetchValue('SELECT MIN(id) FROM categories');
        $results = [];
        foreach (['individual', 'single', 'batch', 'resumable'] as $mode) {
            $prefix = 'tcimpf-' . substr($mode, 0, 2) . '-' . bin2hex(random_bytes(3)) . '-';
            $schema->db->execute('INSERT INTO products (category_id, sku, name, price_minor, active) VALUES (?, ?, ?, 100, TRUE)', [$categoryId, $prefix . '00007', 'preexisting duplicate']);
            $inserted = 0;
            $errors = 0;
            $writeOne = static function (int $index) use ($schema, $mode, $categoryId, $prefix): int {
                $sku = sprintf('%s%05d', $prefix, $index);
                $conflict = $mode === 'resumable' ? ' ON CONFLICT (sku) DO NOTHING' : '';
                return $schema->db->execute(
                    'INSERT INTO products (category_id, sku, name, price_minor, active) VALUES (?, ?, ?, 100, TRUE)' . $conflict,
                    [$categoryId, $sku, 'imported ' . $sku],
                );
            };
            if ($mode === 'individual' || $mode === 'resumable') {
                for ($i = 0; $i < 12; $i++) {
                    try {
                        $inserted += $writeOne($i);
                    } catch (Throwable) {
                        $errors++;
                    }
                }
            } elseif ($mode === 'single') {
                try {
                    $schema->transactions->transactional(static function () use ($writeOne): void {
                        for ($i = 0; $i < 12; $i++) {
                            $writeOne($i);
                        }
                    });
                } catch (Throwable) {
                    $errors++;
                }
            } else {
                try {
                    foreach (array_chunk(range(0, 11), 5) as $batch) {
                        $inserted += $schema->transactions->transactional(static function () use ($batch, $writeOne): int {
                            $count = 0;
                            foreach ($batch as $index) {
                                $count += $writeOne($index);
                            }
                            return $count;
                        });
                    }
                } catch (Throwable) {
                    $errors++;
                }
            }
            $visible = (int) $schema->db->fetchValue('SELECT COUNT(*) FROM products WHERE sku LIKE ?', [$prefix . '%']);
            $results[$mode] = ['insertedRowCount' => $inserted, 'errors' => $errors, 'visibleRowsIncludingDuplicate' => $visible];
        }
        check($failures, 'individual autocommit tolerant import keeps valid rows around one bad row', $results['individual'], ['insertedRowCount' => 11, 'errors' => 1, 'visibleRowsIncludingDuplicate' => 12]);
        check($failures, 'single-transaction import rolls back the whole import after one bad row', $results['single'], ['insertedRowCount' => 0, 'errors' => 1, 'visibleRowsIncludingDuplicate' => 1]);
        check($failures, 'batch import keeps prior batches but rolls back the affected batch after one bad row', $results['batch'], ['insertedRowCount' => 5, 'errors' => 1, 'visibleRowsIncludingDuplicate' => 6]);
        check($failures, 'resumable import tolerates a duplicate without failing valid rows', $results['resumable'], ['insertedRowCount' => 11, 'errors' => 0, 'visibleRowsIncludingDuplicate' => 12]);
        return $results;
    } finally {
        $schema->drop();
    }
}

/** @return array<string,mixed> */
function resumableImportCheck(array &$failures): array
{
    [$schema] = world('t2');
    try {
        $categoryId = (int) $schema->db->fetchValue('SELECT MIN(id) FROM categories');
        $prefix = 'tcres-' . bin2hex(random_bytes(4)) . '-';
        $insertOne = static function (int $index) use ($schema, $categoryId, $prefix): int {
            return $schema->db->execute(
                'INSERT INTO products (category_id, sku, name, price_minor, active) VALUES (?, ?, ?, 100, TRUE) ON CONFLICT (sku) DO NOTHING',
                [$categoryId, sprintf('%s%05d', $prefix, $index), 'resumable product'],
            );
        };
        $processedBeforeInterruption = 0;
        try {
            for ($i = 0; $i < 8; $i++) {
                if ($i === 5) {
                    throw new RuntimeException('simulated interruption');
                }
                $processedBeforeInterruption += $insertOne($i);
            }
        } catch (RuntimeException) {
        }
        $retryInserted = 0;
        for ($i = 0; $i < 8; $i++) {
            $retryInserted += $insertOne($i);
        }
        $secondRetryInserted = 0;
        for ($i = 0; $i < 8; $i++) {
            $secondRetryInserted += $insertOne($i);
        }
        $visible = (int) $schema->db->fetchValue('SELECT COUNT(*) FROM products WHERE sku LIKE ?', [$prefix . '%']);
        $distinct = (int) $schema->db->fetchValue('SELECT COUNT(DISTINCT sku) FROM products WHERE sku LIKE ?', [$prefix . '%']);
        $result = [
            'processedBeforeInterruption' => $processedBeforeInterruption,
            'retryInserted' => $retryInserted,
            'secondRetryInserted' => $secondRetryInserted,
            'visibleRows' => $visible,
            'distinctSkus' => $distinct,
        ];
        check($failures, 'interrupted idempotent import resumes without duplicates', $result, [
            'processedBeforeInterruption' => 5,
            'retryInserted' => 3,
            'secondRetryInserted' => 0,
            'visibleRows' => 8,
            'distinctSkus' => 8,
        ]);
        return $result;
    } finally {
        $schema->drop();
    }
}

/** @return array<string,mixed> */
function concurrentReservationCheck(array &$failures): array
{
    $results = [];
    foreach (['t1', 't2', 't3'] as $variant) {
        [$schema] = world($variant);
        try {
            $schema->db->execute('UPDATE stock_levels SET on_hand = 2, reserved = 1 WHERE product_id = 1 AND warehouse_id = 1');
            $outcomes = [];
            $processes = [];
            foreach (['first', 'second'] as $name) {
                $pipes = null;
                $process = proc_open(
                    [PHP_BINARY, dirname(__DIR__) . '/bin/transaction-reservation-child.php', $schema->schema, $variant],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                if (!is_resource($process)) {
                    throw new RuntimeException('Cannot start reservation child process');
                }
                fclose($pipes[0]);
                $processes[$name] = ['process' => $process, 'pipes' => $pipes];
            }
            foreach ($processes as $name => $child) {
                $stdout = stream_get_contents($child['pipes'][1]);
                $stderr = stream_get_contents($child['pipes'][2]);
                fclose($child['pipes'][1]);
                fclose($child['pipes'][2]);
                $exit = proc_close($child['process']);
                $outcome = json_decode((string) $stdout, true);
                if (!is_array($outcome)) {
                    $outcome = ['outcome' => 'invalid-child-result', 'stdout' => $stdout, 'stderr' => $stderr, 'exit' => $exit];
                }
                $outcomes[$name] = $outcome;
            }
            $successes = count(array_filter($outcomes, static fn (array $row): bool => ($row['outcome'] ?? null) === 'reserved'));
            $insufficient = count(array_filter($outcomes, static fn (array $row): bool => str_contains((string) ($row['message'] ?? ''), 'Insufficient available stock')));
            $available = inventoryAvailable($schema);
            $results[$variant] = ['outcomes' => $outcomes, 'successes' => $successes, 'insufficientStockFailures' => $insufficient, 'availableAfter' => $available];
            check($failures, $variant . ' concurrent oversubscription has exactly one winner', [$successes, $insufficient, $available], [1, 1, 0]);
        } finally {
            $schema->drop();
        }
    }
    return $results;
}

/** @return array<string,mixed> */
function stockLockWaitCheck(array &$failures): array
{
    [$schema] = world('t3');
    $backendFile = dirname(__DIR__) . '/runtime/tclock-' . bin2hex(random_bytes(4)) . '.pid';
    try {
        $schema->db->execute('UPDATE stock_levels SET on_hand = 100, reserved = 0 WHERE product_id = 1 AND warehouse_id = 1');
        $holder = $schema->independentPdo();
        $holder->beginTransaction();
        $holder->exec('UPDATE stock_levels SET reserved = reserved + 0 WHERE product_id = 1 AND warehouse_id = 1');

        $pipes = null;
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/transaction-reservation-child.php', $schema->schema, 't3', $backendFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start lock-wait reservation child');
        }
        fclose($pipes[0]);
        $backendPid = null;
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            if (is_file($backendFile)) {
                $backendPid = (int) trim((string) file_get_contents($backendFile));
                break;
            }
            usleep(10000);
        }
        if ($backendPid === null) {
            throw new RuntimeException('Timed out waiting for lock-wait backend pid');
        }
        $observation = null;
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            $row = $schema->db->fetchOne(
                'SELECT state, wait_event_type, wait_event FROM pg_stat_activity WHERE pid = ?',
                [$backendPid],
            );
            if (is_array($row) && ($row['wait_event_type'] ?? null) === 'Lock') {
                $observation = $row;
                break;
            }
            usleep(10000);
        }
        usleep(200000);
        $holder->commit();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $outcome = json_decode((string) $stdout, true);
        if (!is_array($outcome)) {
            $outcome = ['outcome' => 'invalid-child-result', 'stdout' => $stdout, 'stderr' => $stderr];
        }
        $result = [
            'backendObservation' => $observation,
            'writerOutcome' => $outcome,
            'availableAfter' => inventoryAvailable($schema),
        ];
        check($failures, 'stock reservation waits on PostgreSQL row lock then succeeds cleanly', [
            is_array($observation),
            $observation['state'] ?? null,
            $outcome['outcome'] ?? null,
            inventoryAvailable($schema),
        ], [true, 'active', 'reserved', 99]);
        return $result;
    } finally {
        @unlink($backendFile);
        if (isset($holder) && $holder->inTransaction()) {
            $holder->rollBack();
        }
        $schema->drop();
    }
}

/** @return array{0:TransactionCostSchema,1:array{catalog:ProductCatalog,customers:CustomerRegistry,inventory:Inventory,orders:OrderService,boundary:TransactionBoundary}} */
function world(string $variant): array
{
    $recorder = new TransactionTaxRecorder();
    $schema = TransactionCostSchema::create('tc_m_' . $variant . '_' . bin2hex(random_bytes(4)), $recorder);
    try {
        $services = $schema->services($variant);
        seed($schema, $services);
        return [$schema, $services];
    } catch (Throwable $error) {
        $schema->drop();
        throw $error;
    }
}

/** @param array{catalog:ProductCatalog,customers:CustomerRegistry,inventory:Inventory,orders:OrderService,boundary:TransactionBoundary} $services */
function seed(TransactionCostSchema $schema, array $services): void
{
    (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed(WorldProfile::probe());
}

/** @return array<string,int|string> */
function state(TransactionCostSchema $schema): array
{
    $state = [];
    foreach (['categories', 'products', 'warehouses', 'stock_levels', 'customers', 'orders', 'order_lines', 'stock_movements', 'payments'] as $table) {
        $state[$table] = (int) $schema->db->fetchValue('SELECT COUNT(*) FROM ' . $table);
    }
    $state['reservedTotal'] = (int) $schema->db->fetchValue('SELECT COALESCE(SUM(reserved), 0) FROM stock_levels');
    $state['onHandTotal'] = (int) $schema->db->fetchValue('SELECT COALESCE(SUM(on_hand), 0) FROM stock_levels');
    $state['orderTotalMinor'] = (int) $schema->db->fetchValue('SELECT COALESCE(SUM(total_minor), 0) FROM orders');
    $state['paymentTotalMinor'] = (int) $schema->db->fetchValue('SELECT COALESCE(SUM(amount_minor), 0) FROM payments');
    $orderBy = [
        'categories' => 'id',
        'products' => 'id',
        'warehouses' => 'id',
        'stock_levels' => 'product_id, warehouse_id',
        'customers' => 'id',
        'orders' => 'id',
        'order_lines' => 'id',
        'stock_movements' => 'id',
        'payments' => 'id',
    ];
    foreach ($orderBy as $table => $columns) {
        $state[$table . 'ContentHash'] = hash('sha256', json_encode($schema->db->fetchAll('SELECT * FROM ' . $table . ' ORDER BY ' . $columns), JSON_THROW_ON_ERROR));
    }
    return $state;
}

function inventoryAvailable(TransactionCostSchema $schema): int
{
    return (int) $schema->db->fetchValue('SELECT on_hand - reserved FROM stock_levels WHERE product_id = 1 AND warehouse_id = 1');
}

function check(array &$failures, string $name, mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        $failures[] = $name . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual);
    }
}
