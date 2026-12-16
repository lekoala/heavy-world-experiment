#!/usr/bin/env php
<?php

declare(strict_types=1);

use HeavyWorld\Domain\ProductCatalog;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\TransactionCost\NativeSqlTransactionBoundary;
use HeavyWorld\TransactionCost\ParticipatingTransactionBoundary;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['profiles::', 'cycles::', 'orders::', 'import-rows::', 'out::']);
$profiles = array_values(array_filter(explode(',', (string) ($options['profiles'] ?? 'small,standard'))));
$cycleCount = isset($options['cycles']) ? max(1, (int) $options['cycles']) : 5;
$orderOverride = isset($options['orders']) ? (int) $options['orders'] : null;
$importOverride = isset($options['import-rows']) ? (int) $options['import-rows'] : null;
$out = (string) ($options['out'] ?? 'benchmarks/results/transaction-cost.json');
$startedAt = microtime(true);
$cpuStarted = cpuMs();
$orderCells = [];
$importCells = [];
$executionIndex = 0;
$orderRotation = 0;
$importRotation = 0;

foreach ($profiles as $profileName) {
    $profile = match ($profileName) {
        'small' => WorldProfile::small(),
        'standard' => WorldProfile::standard(),
        'probe' => WorldProfile::probe(),
        default => throw new RuntimeException('Unknown transaction-cost profile: ' . $profileName),
    };
    $orderOperations = $orderOverride ?? ($profileName === 'small' ? 20 : 50);
    $importRows = $importOverride ?? ($profileName === 'small' ? 100 : 250);
    if ($orderOperations < 1 || $importRows < 1) {
        throw new RuntimeException('Transaction-cost workloads require at least one order and one import row');
    }

    foreach (['shared', 'committed'] as $environment) {
        foreach (rotated(['t1', 't2', 't3'], $orderRotation++) as $variant) {
            $executionIndex++;
            $orderCells[] = measureOrderCell($profile, $environment, $variant, $orderOperations, $cycleCount, $executionIndex);
        }
        foreach (rotated(['autocommit', 'single', 'batch10', 'batch50', 'resumable'], $importRotation++) as $mode) {
            $executionIndex++;
            $importCells[] = measureImportCell($profile, $environment, $mode, $importRows, $cycleCount, $executionIndex);
        }
    }
}

$artifact = [
    'schemaVersion' => 1,
    'experiment' => 'transaction-cost',
    'protocol' => [
        'transactionVariants' => [
            't1' => 'reference: every independently transactional service uses a transaction; nested calls use savepoints',
            't2' => 'use-case-owned transactions: nested participants join the enclosing transaction without savepoints; independent public operations still start one',
            't3' => 'T2 plus native single-statement atomicity for proven one-statement operations, including data-modifying CTE inventory writes',
        ],
        'environments' => [
            'shared' => 'strategy-C-like shared-world isolation: fixture construction stays inside one outer transaction and each measured scenario is wrapped in a case savepoint; application autocommit mode still participates in that ambient transaction',
            'committed' => 'committed database state on connections independent of the shared-world ambient transaction: explicit operations perform real commits and single statements are autocommitted',
        ],
        'orderWorkload' => 'repeated two-line order placement followed by cancel for even operations and payment confirmation for odd operations; operations are repeated in one prepared world per cell',
        'importWorkload' => 'independent catalogue product inserts; batch10/batch50 use groups of 10 or 50 rows; resumable uses INSERT ... ON CONFLICT DO NOTHING and measures an immediate retry',
        'profiles' => $profiles,
        'cycles' => $cycleCount,
        'workerCount' => 1,
        'suiteIdentity' => 'transaction-cost-order-and-catalog-import-v1',
        'cpuScope' => 'CPU times cover this PHP benchmark process only and exclude the PostgreSQL server process',
        'transactionDurationScope' => 'explicit transaction duration is measured from BEGIN to COMMIT/ROLLBACK on the metered connection; autocommit implicit transactions are outside application-visible transaction control',
        'wallScope' => 'workload wall and CPU times cover repeated business operations only; case-savepoint open/close time and transaction control are reported separately as isolation fields; resumable retry cost is reported separately from the initial import',
        'executionOrdering' => 'variant and import-mode execution order is deterministically rotated across profile/environment cells to reduce fixed-order cache bias; executionIndex is recorded in each cell',
    ],
    'environment' => [
        'php' => PHP_VERSION,
        'postgresql' => postgresqlVersion(),
        'dependencies' => composerDependencyRevisions(),
    ],
    'wallMs' => round(elapsed($startedAt), 3),
    'cpuMs' => round(cpuMs() - $cpuStarted, 3),
    'orderCells' => $orderCells,
    'importCells' => $importCells,
];

if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ' . $out . "\n";

function measureOrderCell(WorldProfile $profile, string $environment, string $variant, int $operations, int $cycles, int $executionIndex): array
{
    $schemaName = 'tc_o_' . substr($environment, 0, 1) . '_' . $variant . '_' . bin2hex(random_bytes(4));
    $recorder = new TransactionTaxRecorder();
    $schema = TransactionCostSchema::create($schemaName, $recorder);
    try {
        [$fixture, $services] = prepareWorld($schema, $profile, $environment, $variant);
        $orderWall = [];
        $completionWall = [];
        $measurements = [];
        $isolationMs = 0.0;
        $isolationOpenTax = null;
        $isolationCloseTax = null;

        if ($environment === 'shared') {
            $recorder->reset();
            $caseStart = microtime(true);
            $recorder->withOrigin('test-isolation', static function () use ($schema, $recorder): void {
                $recorder->operation('isolation.case-open', static function () use ($schema): void {
                    $schema->transactions->createSavepoint('hw_case');
                });
            });
            $isolationMs += elapsed($caseStart);
            $isolationOpenTax = $recorder->export();
        }
        $recorder->reset();
        $sqlBefore = sqlSnapshot($schema);
        $workloadCpuStart = cpuMs();
        $workloadStart = microtime(true);

        for ($cycle = 1; $cycle <= $cycles; $cycle++) {
            for ($index = 0; $index < $operations; $index++) {
                $operation = (($cycle - 1) * $operations) + $index;
                $reference = sprintf('tc-%s-%s-order-%05d', $environment, $variant, $operation);
                $lines = [
                    ['productId' => 1 + ($operation % max(1, $profile->products)), 'warehouseId' => 1, 'quantity' => 1],
                    ['productId' => 1 + (($operation + 1) % max(1, $profile->products)), 'warehouseId' => min(2, $profile->warehouses), 'quantity' => 1],
                ];
                $start = microtime(true);
                $orderId = $recorder->withOrigin('business', static fn (): int => $services['orders']->placeOrder($reference, 1, $lines));
                $placeMs = elapsed($start);
                $orderWall[] = $placeMs;

                $start = microtime(true);
                if ($operation % 2 === 0) {
                    $recorder->withOrigin('business', static function () use ($services, $orderId): void {
                        $services['orders']->cancelOrder($orderId);
                    });
                    $completion = 'cancel';
                } else {
                    $recorder->withOrigin('business', static function () use ($services, $orderId): void {
                        $services['orders']->confirmPayment($orderId);
                    });
                    $completion = 'paid';
                }
                $completeMs = elapsed($start);
                $completionWall[] = $completeMs;
                $measurements[] = ['operation' => $operation, 'placeMs' => round($placeMs, 3), 'completionMs' => round($completeMs, 3), 'completion' => $completion];
            }
        }

        $workloadMs = elapsed($workloadStart);
        $workloadCpuMs = cpuMs() - $workloadCpuStart;
        $sqlAfter = sqlSnapshot($schema);
        $tax = $recorder->export();
        $state = databaseState($schema);
        if ($environment === 'shared') {
            $recorder->reset();
            $caseStart = microtime(true);
            $recorder->withOrigin('test-isolation', static function () use ($schema, $recorder): void {
                $recorder->operation('isolation.case-close', static function () use ($schema): void {
                    $schema->transactions->rollbackToSavepoint('hw_case');
                    $schema->transactions->releaseSavepoint('hw_case');
                });
            });
            $isolationMs += elapsed($caseStart);
            $isolationCloseTax = $recorder->export();
        }

        return [
            'profile' => $profile->name,
            'environment' => $environment,
            'variant' => $variant,
            'executionIndex' => $executionIndex,
            'operationsPerCycle' => $operations,
            'cycles' => $cycles,
            'totalOrderOperations' => $operations * $cycles,
            'fixture' => $fixture,
            'workload' => [
                'wallMs' => round($workloadMs, 3),
                'cpuMs' => round($workloadCpuMs, 3),
                'isolationMs' => round($isolationMs, 3),
                'isolationOpenTax' => $isolationOpenTax,
                'isolationCloseTax' => $isolationCloseTax,
                'placeMsMedian' => round(median($orderWall), 3),
                'completionMsMedian' => round(median($completionWall), 3),
                'sql' => sqlDiff($sqlAfter, $sqlBefore),
                'transactionTax' => $tax,
                'resultState' => $state,
            ],
            'operationMeasurements' => $measurements,
        ];
    } finally {
        cleanupSchema($schema, $environment);
    }
}

/** @return array{0:array<string,mixed>,1:array<string,mixed>} */
function prepareWorld(TransactionCostSchema $schema, WorldProfile $profile, string $environment, string $variant): array
{
    $services = $schema->services($variant);
    $recorder = $schema->recorder;
    $schema->metrics->phase = 'seed';
    $fixtureStart = microtime(true);
    $recorder->reset();
    if ($environment === 'shared') {
        $recorder->withOrigin('test-isolation', static function () use ($schema, $recorder): void {
            $recorder->operation('isolation.shared-world-begin', static function () use ($schema): void {
                $schema->transactions->begin();
            });
        });
    }
    $recorder->withOrigin('fixture-construction', static function () use ($services, $profile): void {
        (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed($profile);
    });
    $fixtureMs = elapsed($fixtureStart);
    $fixture = [
        'wallMs' => round($fixtureMs, 3),
        'seedSqlCount' => $schema->metrics->seedSqlCount,
        'seedDurationMs' => round($schema->metrics->seedDurationMs, 3),
        'transactionTax' => $recorder->export(),
    ];
    $schema->metrics->phase = 'test';
    return [$fixture, $services];
}

/** @return array<string,mixed> */
function measureImportCell(WorldProfile $profile, string $environment, string $mode, int $rows, int $cycles, int $executionIndex): array
{
    $schemaName = 'tc_i_' . substr($environment, 0, 1) . '_' . substr($mode, 0, 2) . '_' . bin2hex(random_bytes(4));
    $recorder = new TransactionTaxRecorder();
    $schema = TransactionCostSchema::create($schemaName, $recorder);
    try {
        // Imports need only the reference category shape, but use the real service-built world
        // so every cell has the same catalog/stock row inventory and sequence state.
        [$fixture] = prepareWorld($schema, $profile, $environment, 't2');
        $catalog = match ($mode) {
            'autocommit' => new ProductCatalog($schema->db, new NativeSqlTransactionBoundary($schema->transactions, $recorder)),
            default => new ProductCatalog($schema->db, new ParticipatingTransactionBoundary($schema->transactions, $recorder)),
        };
        $categoryId = (int) $schema->db->fetchValue('SELECT MIN(id) FROM categories');
        $insertedTotal = 0;
        $wallValues = [];
        $measurements = [];
        $isolationMs = 0.0;
        $isolationOpenTax = null;
        $isolationCloseTax = null;

        if ($environment === 'shared') {
            $recorder->reset();
            $caseStart = microtime(true);
            $recorder->withOrigin('test-isolation', static function () use ($schema, $recorder): void {
                $recorder->operation('isolation.case-open', static function () use ($schema): void {
                    $schema->transactions->createSavepoint('hw_case');
                });
            });
            $isolationMs += elapsed($caseStart);
            $isolationOpenTax = $recorder->export();
        }
        $recorder->reset();
        $sqlBefore = sqlSnapshot($schema);
        $workloadCpuStart = cpuMs();
        $workloadStart = microtime(true);

        $prefixes = [];
        for ($cycle = 1; $cycle <= $cycles; $cycle++) {
            $prefix = sprintf('tcimp-%s-%s-c%d-', substr($environment, 0, 1), substr($mode, 0, 2), $cycle) . bin2hex(random_bytes(3)) . '-';
            $prefixes[] = $prefix;
            $start = microtime(true);
            $inserted = runImport($schema, $catalog, $mode, $rows, $categoryId, $prefix);
            $wall = elapsed($start);
            $insertedTotal += $inserted;
            $wallValues[] = $wall;
            $measurements[] = ['cycle' => $cycle, 'rows' => $rows, 'inserted' => $inserted, 'wallMs' => round($wall, 3)];
        }

        $workloadMs = elapsed($workloadStart);
        $workloadCpuMs = cpuMs() - $workloadCpuStart;
        $sqlAfter = sqlSnapshot($schema);
        $mainTax = $recorder->export();
        $mainSql = sqlDiff($sqlAfter, $sqlBefore);

        $retry = null;
        if ($mode === 'resumable') {
            $recorder->reset();
            $retrySqlBefore = sqlSnapshot($schema);
            $retryCpuStart = cpuMs();
            $retryStart = microtime(true);
            $retryInserted = runImport($schema, $catalog, $mode, $rows, $categoryId, (string) $prefixes[0]);
            $retry = [
                'wallMs' => round(elapsed($retryStart), 3),
                'cpuMs' => round(cpuMs() - $retryCpuStart, 3),
                'inserted' => $retryInserted,
                'sql' => sqlDiff(sqlSnapshot($schema), $retrySqlBefore),
                'transactionTax' => $recorder->export(),
            ];
        }

        $state = databaseState($schema);
        if ($environment === 'shared') {
            $recorder->reset();
            $caseStart = microtime(true);
            $recorder->withOrigin('test-isolation', static function () use ($schema, $recorder): void {
                $recorder->operation('isolation.case-close', static function () use ($schema): void {
                    $schema->transactions->rollbackToSavepoint('hw_case');
                    $schema->transactions->releaseSavepoint('hw_case');
                });
            });
            $isolationMs += elapsed($caseStart);
            $isolationCloseTax = $recorder->export();
        }

        return [
            'profile' => $profile->name,
            'environment' => $environment,
            'mode' => $mode,
            'executionIndex' => $executionIndex,
            'rowsPerCycle' => $rows,
            'cycles' => $cycles,
            'insertedTotal' => $insertedTotal,
            'fixture' => $fixture,
            'workload' => [
                'wallMs' => round($workloadMs, 3),
                'cpuMs' => round($workloadCpuMs, 3),
                'cycleMsMedian' => round(median($wallValues), 3),
                'isolationMs' => round($isolationMs, 3),
                'isolationOpenTax' => $isolationOpenTax,
                'isolationCloseTax' => $isolationCloseTax,
                'sql' => $mainSql,
                'transactionTax' => $mainTax,
                'resumableRetry' => $retry,
                'resultState' => $state,
            ],
            'cycleMeasurements' => $measurements,
        ];
    } finally {
        cleanupSchema($schema, $environment);
    }
}

function runImport(TransactionCostSchema $schema, HeavyWorld\Domain\ProductCatalog $catalog, string $mode, int $rows, int $categoryId, string $prefix): int
{
    $recorder = $schema->recorder;
    $insertOne = static function (int $index) use ($catalog, $categoryId, $prefix): int {
        $sku = sprintf('%s%05d', $prefix, $index);
        $catalog->createProduct($sku, 'Imported product ' . $sku, $categoryId, 1000 + ($index % 500));
        return 1;
    };
    $insertResumable = static function (int $index) use ($schema, $categoryId, $prefix): int {
        $sku = sprintf('%s%05d', $prefix, $index);
        return $schema->db->execute(
            'INSERT INTO products (category_id, sku, name, price_minor, active) VALUES (?, ?, ?, ?, TRUE) ON CONFLICT (sku) DO NOTHING',
            [$categoryId, $sku, 'Imported product ' . $sku, 1000 + ($index % 500)],
        );
    };

    return $recorder->withOrigin('business', static function () use ($schema, $recorder, $mode, $rows, $insertOne, $insertResumable): int {
        if ($mode === 'autocommit') {
            $inserted = 0;
            for ($i = 0; $i < $rows; $i++) {
                $inserted += $insertOne($i);
            }
            return $inserted;
        }
        if ($mode === 'resumable') {
            $inserted = 0;
            for ($i = 0; $i < $rows; $i++) {
                $inserted += $insertResumable($i);
            }
            return $inserted;
        }
        if ($mode === 'single') {
            return $recorder->operation('import.single-transaction', static function () use ($schema, $rows, $insertOne): int {
                return $schema->transactions->transactional(static function () use ($rows, $insertOne): int {
                    $inserted = 0;
                    for ($i = 0; $i < $rows; $i++) {
                        $inserted += $insertOne($i);
                    }
                    return $inserted;
                });
            });
        }
        if ($mode === 'batch10' || $mode === 'batch50') {
            $batchSize = $mode === 'batch10' ? 10 : 50;
            $inserted = 0;
            foreach (array_chunk(range(0, $rows - 1), $batchSize) as $batch) {
                $inserted += $recorder->operation('import.batch' . $batchSize, static function () use ($schema, $batch, $insertOne): int {
                    return $schema->transactions->transactional(static function () use ($batch, $insertOne): int {
                        $count = 0;
                        foreach ($batch as $index) {
                            $count += $insertOne($index);
                        }
                        return $count;
                    });
                });
            }
            return $inserted;
        }
        throw new RuntimeException('Unknown import mode: ' . $mode);
    });
}

/** @return array<string,int|float> */
function sqlSnapshot(TransactionCostSchema $schema): array
{
    return [
        'seedSqlCount' => $schema->metrics->seedSqlCount,
        'testSqlCount' => $schema->metrics->testSqlCount,
        'seedDurationMs' => $schema->metrics->seedDurationMs,
        'testDurationMs' => $schema->metrics->testDurationMs,
    ];
}

/** @param array<string,int|float> $after @param array<string,int|float> $before @return array<string,int|float> */
function sqlDiff(array $after, array $before): array
{
    $diff = [];
    foreach ($after as $key => $value) {
        $diff[$key] = is_float($value) ? round($value - (float) $before[$key], 3) : $value - $before[$key];
    }
    return $diff;
}

/** @return array<string,int> */
function databaseState(TransactionCostSchema $schema): array
{
    $result = [];
    foreach (['categories', 'products', 'warehouses', 'stock_levels', 'customers', 'orders', 'order_lines', 'stock_movements', 'payments'] as $table) {
        $result[$table] = (int) $schema->db->fetchValue('SELECT COUNT(*) FROM ' . $table);
    }
    $result['reservedTotal'] = (int) $schema->db->fetchValue('SELECT COALESCE(SUM(reserved), 0) FROM stock_levels');
    $result['orderTotalMinor'] = (int) $schema->db->fetchValue('SELECT COALESCE(SUM(total_minor), 0) FROM orders');
    return $result;
}

function cleanupSchema(TransactionCostSchema $schema, string $environment): void
{
    try {
        if ($environment === 'shared' && $schema->transactions->depth() === 1) {
            $schema->transactions->rollBack();
        }
    } catch (Throwable) {
    }
    try {
        $schema->drop();
    } catch (Throwable) {
    }
}

/** @param list<string> $values @return list<string> */
function rotated(array $values, int $rotation): array
{
    $offset = $rotation % count($values);
    return [...array_slice($values, $offset), ...array_slice($values, 0, $offset)];
}

function elapsed(float $start): float
{
    return (microtime(true) - $start) * 1000;
}

function cpuMs(): float
{
    $usage = getrusage();
    return (($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000) + (($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000);
}

/** @param list<float> $values */
function median(array $values): float
{
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $middle = intdiv(count($values), 2);
    return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

function adminPdo(): PDO
{
    return new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function postgresqlVersion(): string
{
    return (string) adminPdo()->query('SHOW server_version')->fetchColumn();
}

/** @return array<string,array{version:string,reference:string}> */
function composerDependencyRevisions(): array
{
    $lock = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $result = [];
    foreach (['lekoala/kaly-db', 'lekoala/kaly-tests', 'lekoala/kaly-mago', 'carthage-software/mago'] as $name) {
        foreach (['packages', 'packages-dev'] as $section) {
            foreach (($lock[$section] ?? []) as $package) {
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
