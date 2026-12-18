#!/usr/bin/env php
<?php

declare(strict_types=1);

use HeavyWorld\CoordinationTax\CoordinationOperationPlan;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;

require dirname(__DIR__) . '/vendor/autoload.php';

const COORDINATION_RUSAGE_CHILDREN = 1;

$options = getopt('', [
    'operations::',
    'workers::',
    'work-ms::',
    'repetitions::',
    'groups::',
    'profile::',
    'seed::',
    'out::',
]);
$operationsTotal = max(1, (int) ($options['operations'] ?? 72));
$workersList = parsePositiveIntList((string) ($options['workers'] ?? '1,4,8'), 'workers');
$workMs = (float) ($options['work-ms'] ?? 2.0);
if ($workMs < 0.0) {
    throw new RuntimeException('work-ms must be non-negative');
}
$repetitions = max(1, (int) ($options['repetitions'] ?? 2));
$groups = array_values(array_filter(explode(',', (string) ($options['groups'] ?? 'distribution,architecture,retry'))));
$profileName = (string) ($options['profile'] ?? 'coordination');
$seed = (int) ($options['seed'] ?? 20261218);
if ($seed === 0) {
    throw new RuntimeException('seed must be non-zero so the xorshift operation plan is reproducible');
}
$out = (string) ($options['out'] ?? 'benchmarks/results/coordination-tax.json');
$profile = match ($profileName) {
    'coordination' => WorldProfile::coordination(),
    'coordination-probe' => WorldProfile::coordinationProbe(),
    default => throw new RuntimeException('Unknown coordination profile: ' . $profileName),
};

$startedAt = microtime(true);
$cpuStarted = cpuMs();
$cells = [];
$executionIndex = 0;
$baseCells = plannedCells($workersList, $groups);

for ($repetition = 1; $repetition <= $repetitions; $repetition++) {
    $schemaName = 'ctx_' . $repetition . '_' . bin2hex(random_bytes(4));
    $recorder = new TransactionTaxRecorder();
    $schema = TransactionCostSchema::create($schemaName, $recorder);
    try {
        prepareCoordinationWorld($schema, $profile);
        $world = coordinationWorldMetadata($schema, $profile);
        foreach (orderedCells($baseCells, $repetition) as $baseCell) {
            $executionIndex++;
            $cellOperationsTotal = $baseCell['group'] === 'retry'
                ? min($operationsTotal, max(8, intdiv($operationsTotal, 4)))
                : $operationsTotal;
            $cells[] = runCell(
                $schema,
                $world,
                $baseCell,
                $cellOperationsTotal,
                $workMs,
                $repetition,
                $executionIndex,
                $seed,
            );
        }
    } finally {
        $schema->drop();
    }
}

$artifact = [
    'schemaVersion' => 1,
    'experiment' => 'coordination-tax',
    'protocol' => [
        'objective' => 'Measure the economic behavior of concurrent business operations that coordinate through PostgreSQL row locks, rather than re-proving stock atomicity.',
        'executionModel' => 'Each worker is an independent child PHP process with one independent PostgreSQL connection. Workers connect first, publish their backend pid, then wait on a common start file before executing a deterministic round-robin share of operations.',
        'distributions' => [
            'uniform' => 'one-line orders deterministically spread across every product',
            'popular' => 'one-line orders with an exact rounded 80 percent share spread across two popular products and the complement spread across the rest of the catalogue; labels and product pools are precomputed once per cell with the recorded xorshift seed',
            'hot' => 'one-line orders all targeting the first product',
            'pair-hot' => 'two-line orders alternating product order A,B and B,A to create opposing lock acquisition orders',
        ],
        'workShapes' => [
            'baseline' => 'no controlled application work',
            'outside' => 'controlled CPU work completes before the business transaction starts and is repeated for each retry attempt',
            'inside' => 'the same controlled CPU work runs after stock-row lock acquisition and before commit through the coordination query observer after a successful critical stock-reservation statement completes',
        ],
        'transactionVariants' => [
            't1' => 'nested participants use savepoints',
            't2' => 'nested participants join the enclosing transaction',
            't3' => 'T2 plus native single-statement inventory atomicity where applicable',
        ],
        'retryPolicy' => [
            'none' => 'no retry; PostgreSQL deadlock and serialization failures fail the operation',
            'deadlock-retry' => 'SQLSTATE 40P01/40001 is retried up to four total attempts with no backoff; other failures are not retried',
        ],
        'groups' => $groups,
        'operationsTotal' => $operationsTotal,
        'retryOperationsTotal' => min($operationsTotal, max(8, intdiv($operationsTotal, 4))),
        'workerCounts' => $workersList,
        'controlledWorkMs' => round($workMs, 3),
        'operationSeed' => $seed,
        'operationPlan' => 'the parent precomputes one deterministic line plan per cell; popular-product labels and per-product pools use exact target counts plus a reproducible xorshift shuffle, then every worker reads that shared plan',
        'profile' => $profile->name,
        'suiteIdentity' => 'coordination-tax-row-lock-goodput-v1',
        'cpuScope' => 'CPU time covers the PHP benchmark parent and child processes and excludes the PostgreSQL server process',
        'latencyScope' => 'operation latency includes controlled outside work and every retry attempt; firstAttemptMs excludes retries; transactionMsEstimate is the sum of service-call attempt durations and includes application work inside the transaction',
        'lockWaitScope' => 'critical statement duration is measured exactly in the application observer; pg_stat_activity sampling is secondary evidence only, samples every 5 ms, can miss or misattribute short waits and adds observer load',
        'executionOrdering' => 'repetitions use fresh schemas; odd repetitions execute the base matrix forward and even repetitions execute it in reverse to reduce fixed-order bias; executionIndex and repetition are recorded in every cell; pair-hot retry cells use one quarter of the operations (minimum eight) because PostgreSQL deadlock detection serializes that adversarial workload',
        'resetProtocol' => 'workload-generated orders, payments, lines and movements are deleted between cells and stock rows are restored to the baseline captured immediately after service-built fixture seeding; fixture seeding itself uses real services',
    ],
    'environment' => [
        'php' => PHP_VERSION,
        'cpuCores' => cpuCoreCount(),
        'postgresql' => postgresqlVersion(),
        'postgresqlSettings' => postgresqlSettings(),
        'dependencies' => composerDependencyRevisions(),
    ],
    'wallMs' => round(elapsed($startedAt), 3),
    'cpuMs' => round(cpuMs() - $cpuStarted, 3),
    'cells' => $cells,
];

if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ' . $out . "\n";

/** @return list<int> */
function parsePositiveIntList(string $value, string $name): array
{
    $values = [];
    foreach (array_filter(explode(',', $value)) as $part) {
        $number = (int) $part;
        if ($number < 1) {
            throw new RuntimeException($name . ' entries must be positive integers');
        }
        if (!in_array($number, $values, true)) {
            $values[] = $number;
        }
    }
    if ($values === []) {
        throw new RuntimeException($name . ' cannot be empty');
    }
    sort($values);
    return $values;
}

/** @return list<array<string,mixed>> */
function plannedCells(array $workersList, array $groups): array
{
    $validGroups = ['distribution', 'architecture', 'retry'];
    foreach ($groups as $group) {
        if (!in_array($group, $validGroups, true)) {
            throw new RuntimeException('Unknown coordination group: ' . $group);
        }
    }

    $cells = [];
    if (in_array('distribution', $groups, true)) {
        foreach ($workersList as $workers) {
            foreach (['uniform', 'popular', 'hot'] as $distribution) {
                foreach (['baseline', 'outside', 'inside'] as $workShape) {
                    $cells[] = [
                        'group' => 'distribution',
                        'distribution' => $distribution,
                        'workShape' => $workShape,
                        'variant' => 't2',
                        'workers' => $workers,
                        'retryPolicy' => 'none',
                        'maxAttempts' => 1,
                    ];
                }
            }
        }
    }

    $maxWorkers = max($workersList);
    if (in_array('architecture', $groups, true)) {
        foreach (['t1', 't2', 't3'] as $variant) {
            foreach (['baseline', 'outside', 'inside'] as $workShape) {
                $cells[] = [
                    'group' => 'architecture',
                    'distribution' => 'popular',
                    'workShape' => $workShape,
                    'variant' => $variant,
                    'workers' => $maxWorkers,
                    'retryPolicy' => 'none',
                    'maxAttempts' => 1,
                ];
            }
        }
    }

    if (in_array('retry', $groups, true)) {
        foreach (['none', 'deadlock-retry'] as $retryPolicy) {
            $cells[] = [
                'group' => 'retry',
                'distribution' => 'pair-hot',
                'workShape' => 'inside',
                'variant' => 't2',
                'workers' => $maxWorkers,
                'retryPolicy' => $retryPolicy,
                'maxAttempts' => $retryPolicy === 'deadlock-retry' ? 4 : 1,
            ];
        }
    }

    return $cells;
}

/** @template T @param list<T> $values @return list<T> */
function orderedCells(array $values, int $repetition): array
{
    return $repetition % 2 === 0 ? array_values(array_reverse($values)) : $values;
}

function prepareCoordinationWorld(TransactionCostSchema $schema, WorldProfile $profile): void
{
    $services = $schema->services('t2');
    $seeder = new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']);
    $seeder->seed($profile);
}

/** @return array<string,mixed> */
function coordinationWorldMetadata(TransactionCostSchema $schema, WorldProfile $profile): array
{
    $products = $schema->db->fetchAll('SELECT id FROM products ORDER BY id');
    $warehouses = $schema->db->fetchAll('SELECT id FROM warehouses ORDER BY id');
    $customers = $schema->db->fetchAll('SELECT id FROM customers ORDER BY id');
    $productIds = array_map(static fn (array $row): int => (int) $row['id'], $products);
    $warehouseIds = array_map(static fn (array $row): int => (int) $row['id'], $warehouses);
    $customerIds = array_map(static fn (array $row): int => (int) $row['id'], $customers);
    if (count($productIds) < 2 || $warehouseIds === [] || $customerIds === []) {
        throw new RuntimeException('Coordination world requires at least two products, one warehouse and one customer');
    }
    for ($index = 1; $index < count($productIds); $index++) {
        if ($productIds[$index] !== $productIds[$index - 1] + 1) {
            throw new RuntimeException('Coordination workload requires contiguous product identifiers');
        }
    }

    return [
        'profile' => $profile->name,
        'productFirstId' => $productIds[0],
        'productCount' => count($productIds),
        'warehouseId' => $warehouseIds[0],
        'customerFirstId' => $customerIds[0],
        'customerCount' => count($customerIds),
        'baselineStock' => baselineStock($schema),
    ];
}

/** @return array<string,array{onHand:int,reserved:int}> */
function baselineStock(TransactionCostSchema $schema): array
{
    $rows = $schema->db->fetchAll('SELECT product_id, warehouse_id, on_hand, reserved FROM stock_levels');
    $baseline = [];
    foreach ($rows as $row) {
        $baseline[(int) $row['product_id'] . ':' . (int) $row['warehouse_id']] = [
            'onHand' => (int) $row['on_hand'],
            'reserved' => (int) $row['reserved'],
        ];
    }
    return $baseline;
}

/** @param array<string,mixed> $world @param array<string,mixed> $cellConfig */
function runCell(
    TransactionCostSchema $schema,
    array $world,
    array $cellConfig,
    int $operationsTotal,
    float $workMs,
    int $repetition,
    int $executionIndex,
    int $seed,
): array {
    $referencePrefix = sprintf('ctx-r%02d-c%03d-', $repetition, $executionIndex);
    $cellId = sprintf(
        '%s-%s-%s-%s-w%d-r%d',
        $cellConfig['group'],
        $cellConfig['distribution'],
        $cellConfig['workShape'],
        $cellConfig['variant'],
        $cellConfig['workers'],
        $cellConfig['maxAttempts'],
    );
    resetCoordinationState($schema, $world['baselineStock']);
    $before = coordinationState($schema, $referencePrefix);
    $operationPlan = CoordinationOperationPlan::create(
        $world,
        (string) $cellConfig['distribution'],
        $operationsTotal,
        $seed,
    );

    $runtimeDir = sys_get_temp_dir() . '/heavy-world-coordination-' . bin2hex(random_bytes(4));
    if (!mkdir($runtimeDir, 0777, true) && !is_dir($runtimeDir)) {
        throw new RuntimeException('Cannot create coordination runtime directory');
    }
    $startFile = $runtimeDir . '/start';
    $processes = [];
    $workerCount = (int) $cellConfig['workers'];

    try {
        for ($workerId = 0; $workerId < $workerCount; $workerId++) {
            $readyFile = $runtimeDir . '/ready-' . $workerId . '.json';
            $resultFile = $runtimeDir . '/result-' . $workerId . '.json';
            $configFile = $runtimeDir . '/config-' . $workerId . '.json';
            $stdoutFile = $runtimeDir . '/stdout-' . $workerId . '.log';
            $stderrFile = $runtimeDir . '/stderr-' . $workerId . '.log';
            $config = array_merge($cellConfig, [
                'schema' => $schema->schema,
                'world' => $world,
                'operationPlan' => $operationPlan,
                'seed' => $seed,
                'operationsTotal' => $operationsTotal,
                'workMs' => $workMs,
                'workerId' => $workerId,
                'referencePrefix' => $referencePrefix,
                'readyFile' => $readyFile,
                'startFile' => $startFile,
            ]);
            file_put_contents($configFile, json_encode($config, JSON_THROW_ON_ERROR));
            $pipes = [];
            $resource = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/bin/coordination-tax-worker.php', $configFile, $resultFile],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', $stdoutFile, 'w'],
                    2 => ['file', $stderrFile, 'w'],
                ],
                $pipes,
            );
            if (!is_resource($resource)) {
                throw new RuntimeException('Cannot start coordination worker process');
            }
            $processes[$workerId] = [
                'resource' => $resource,
                'readyFile' => $readyFile,
                'resultFile' => $resultFile,
                'stderrFile' => $stderrFile,
            ];
        }

        $backendPids = awaitWorkerReadiness($processes);
        file_put_contents($startFile, "1\n");
        $wallStart = microtime(true);
        $monitor = monitorWorkers($schema, $processes, $backendPids);
        $wallMs = elapsed($wallStart);
        $workers = [];
        foreach ($processes as $workerId => $process) {
            proc_close($process['resource']);
            $json = file_get_contents($process['resultFile']);
            if (!is_string($json)) {
                throw new RuntimeException('Missing coordination worker result');
            }
            $worker = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($worker)) {
                throw new RuntimeException('Invalid coordination worker result');
            }
            $worker['worker'] = $workerId;
            $stderr = is_file($process['stderrFile']) ? trim((string) file_get_contents($process['stderrFile'])) : '';
            if ($stderr !== '') {
                $worker['processStderr'] = $stderr;
            }
            $workers[] = $worker;
        }

        $after = coordinationState($schema, $referencePrefix);
        $aggregate = aggregateWorkers($workers, $operationsTotal, $wallMs);
        $validation = validateCoordinationState($before, $after, $aggregate);

        return array_merge($cellConfig, [
            'cellId' => $cellId,
            'executionIndex' => $executionIndex,
            'repetition' => $repetition,
            'wallMs' => round($wallMs, 3),
            'workerCount' => (int) $cellConfig['workers'],
            'monitor' => $monitor,
            'aggregate' => $aggregate,
            'validation' => $validation,
            'workers' => summarizeWorkers($workers),
            'operations' => operationRecords($workers),
        ]);
    } finally {
        cleanupRuntimeDirectory($runtimeDir);
    }
}

/** @param array<int,array<string,mixed>> $processes @return list<int> */
function awaitWorkerReadiness(array $processes): array
{
    $backendPids = [];
    $deadline = microtime(true) + 10.0;
    while (microtime(true) < $deadline) {
        $backendPids = [];
        $readyCount = 0;
        $failedResults = 0;
        foreach ($processes as $process) {
            if (is_file($process['readyFile'])) {
                $json = file_get_contents($process['readyFile']);
                $ready = is_string($json) ? json_decode($json, true) : null;
                if (is_array($ready) && isset($ready['backendPid'])) {
                    $backendPids[] = (int) $ready['backendPid'];
                    $readyCount++;
                }
            }
            if (is_file($process['resultFile'])) {
                $failedResults++;
            }
        }
        if ($readyCount === count($processes)) {
            sort($backendPids);
            return $backendPids;
        }
        if ($failedResults > 0) {
            throw new RuntimeException('A coordination worker failed before readiness');
        }
        usleep(10000);
    }
    throw new RuntimeException('Timed out waiting for coordination workers');
}

/** @param array<int,array<string,mixed>> $processes @param list<int> $backendPids */
function monitorWorkers(TransactionCostSchema $schema, array $processes, array $backendPids): array
{
    $remaining = [];
    foreach ($processes as $workerId => $process) {
        $remaining[$workerId] = true;
    }
    $sampleCount = 0;
    $lockWaitBackendSamples = 0;
    $activeWorkerSamples = 0;
    $waitEvents = [];
    $sampleIntervalMs = 5.0;
    $lastSample = 0.0;

    while ($remaining !== []) {
        foreach (array_keys($remaining) as $workerId) {
            $status = proc_get_status($processes[$workerId]['resource']);
            if (!is_array($status) || !$status['running']) {
                unset($remaining[$workerId]);
            }
        }

        $now = microtime(true);
        if (($now - $lastSample) * 1000.0 >= $sampleIntervalMs) {
            $lastSample = $now;
            $sampleCount++;
            $rows = lockActivity($schema, $backendPids);
            $activeWorkerSamples += count($rows);
            foreach ($rows as $row) {
                if (($row['wait_event_type'] ?? null) === 'Lock') {
                    $lockWaitBackendSamples++;
                    $key = (string) ($row['wait_event'] ?? 'unknown');
                    $waitEvents[$key] = ($waitEvents[$key] ?? 0) + 1;
                }
            }
        }
        usleep(1000);
    }

    ksort($waitEvents);
    return [
        'sampleIntervalMs' => $sampleIntervalMs,
        'sampleCount' => $sampleCount,
        'activeWorkerSamples' => $activeWorkerSamples,
        'lockWaitBackendSamples' => $lockWaitBackendSamples,
        'sampledLockWaitMsEstimate' => round($lockWaitBackendSamples * $sampleIntervalMs, 3),
        'waitEvents' => $waitEvents,
        'scope' => 'coarse backend-sample evidence; short waits are missed and this sampled estimate is not a direct total or strict bound',
    ];
}

/** @param list<int> $backendPids @return list<array<string,mixed>> */
function lockActivity(TransactionCostSchema $schema, array $backendPids): array
{
    if ($backendPids === []) {
        return [];
    }
    $ids = implode(',', array_map(static fn (int $pid): int => $pid, $backendPids));
    return $schema->db->fetchAll(
        'SELECT pid, state, wait_event_type, wait_event FROM pg_stat_activity WHERE pid IN (' . $ids . ')',
    );
}

/** @param array<string,array{onHand:int,reserved:int}> $baselineStock */
function resetCoordinationState(TransactionCostSchema $schema, array $baselineStock): void
{
    $schema->db->execute(
        "DELETE FROM payments WHERE order_id IN (SELECT id FROM orders WHERE reference LIKE ?)",
        ['ctx-%'],
    );
    $schema->db->execute("DELETE FROM order_lines WHERE order_id IN (SELECT id FROM orders WHERE reference LIKE ?)", ['ctx-%']);
    $schema->db->execute("DELETE FROM orders WHERE reference LIKE ?", ['ctx-%']);
    $schema->db->execute("DELETE FROM stock_movements WHERE reference LIKE ?", ['ctx-%']);
    foreach ($baselineStock as $key => $stock) {
        [$productId, $warehouseId] = array_map('intval', explode(':', $key));
        $schema->db->execute(
            'UPDATE stock_levels SET on_hand = ?, reserved = ? WHERE product_id = ? AND warehouse_id = ?',
            [$stock['onHand'], $stock['reserved'], $productId, $warehouseId],
        );
    }
}

/** @return array<string,mixed> */
function coordinationState(TransactionCostSchema $schema, string $referencePrefix): array
{
    $stock = $schema->db->fetchOne(
        'SELECT COALESCE(SUM(on_hand), 0) AS on_hand, COALESCE(SUM(reserved), 0) AS reserved,
            BOOL_AND(reserved <= on_hand) AS reserved_within_on_hand
         FROM stock_levels',
    );
    $orders = $schema->db->fetchOne(
        'SELECT COUNT(*) AS orders, COUNT(DISTINCT reference) AS distinct_references FROM orders WHERE reference LIKE ?',
        [$referencePrefix . '%'],
    );
    $lines = $schema->db->fetchOne(
        'SELECT COUNT(*) AS lines, COALESCE(SUM(quantity), 0) AS quantity
         FROM order_lines WHERE order_id IN (SELECT id FROM orders WHERE reference LIKE ?)',
        [$referencePrefix . '%'],
    );
    $movements = $schema->db->fetchOne(
        "SELECT COUNT(*) AS movements FROM stock_movements WHERE reference LIKE ? AND reason = 'reserve'",
        [$referencePrefix . '%'],
    );
    return [
        'stock' => $stock,
        'orders' => $orders,
        'lines' => $lines,
        'movements' => $movements,
    ];
}

/** @param list<array<string,mixed>> $workers */
function aggregateWorkers(array $workers, int $operationsTotal, float $wallMs): array
{
    $operations = operationRecords($workers);
    $successful = array_values(array_filter($operations, static fn (array $operation): bool => (bool) $operation['success']));
    $failed = array_values(array_filter($operations, static fn (array $operation): bool => !(bool) $operation['success']));
    $latencies = array_map(static fn (array $operation): float => (float) $operation['operationMs'], $operations);
    $firstAttempts = array_map(static fn (array $operation): float => (float) $operation['firstAttemptMs'], $operations);
    $transactionEstimates = array_map(static fn (array $operation): float => (float) $operation['transactionMsEstimate'], $operations);
    $attemptCount = array_sum(array_map(static fn (array $operation): int => (int) $operation['attemptCount'], $operations));
    $retryCount = array_sum(array_map(static fn (array $operation): int => (int) $operation['retryCount'], $operations));
    $retryMs = array_sum(array_map(static fn (array $operation): float => (float) $operation['retryMs'], $operations));
    $failureKinds = [];
    foreach ($failed as $operation) {
        $kind = (string) ($operation['failureKind'] ?? 'unknown');
        $failureKinds[$kind] = ($failureKinds[$kind] ?? 0) + 1;
    }
    ksort($failureKinds);

    $metrics = [
        'statementCount' => 0,
        'statementMs' => 0.0,
        'errorCount' => 0,
        'criticalStatementCount' => 0,
        'criticalStatementMs' => 0.0,
    ];
    $transactionControlMs = 0.0;
    $transactionControlCount = 0;
    foreach ($workers as $worker) {
        if (($worker['workerOutcome'] ?? null) !== 'completed') {
            continue;
        }
        foreach ($metrics as $key => $_) {
            $metrics[$key] += $worker['metrics'][$key];
        }
        $categories = $worker['transactionTax']['categories'] ?? [];
        $transactionControlCount += array_sum(array_map('intval', $categories));
        $transactionControlMs += (float) ($worker['transactionTax']['transactionControlMs'] ?? 0.0);
    }

    $recoveredByRetry = count(array_filter($successful, static fn (array $operation): bool => (int) $operation['retryCount'] > 0));
    $failedAfterRetries = count(array_filter($failed, static fn (array $operation): bool => (int) $operation['retryCount'] > 0));
    $deadlockAttempts = 0;
    $serializationFailureAttempts = 0;
    foreach ($operations as $operation) {
        foreach ($operation['attempts'] as $attempt) {
            if (($attempt['sqlstate'] ?? null) === '40P01') {
                $deadlockAttempts++;
            }
            if (($attempt['sqlstate'] ?? null) === '40001') {
                $serializationFailureAttempts++;
            }
        }
    }

    return [
        'operationsPlanned' => $operationsTotal,
        'operationsObserved' => count($operations),
        'productLineCounts' => productLineCounts($operations),
        'operationsSucceeded' => count($successful),
        'operationsFailed' => count($failed),
        'operationsRecoveredByRetry' => $recoveredByRetry,
        'operationsFailedAfterRetries' => $failedAfterRetries,
        'deadlockAttempts' => $deadlockAttempts,
        'serializationFailureAttempts' => $serializationFailureAttempts,
        'successfulQuantity' => array_sum(array_map(static fn (array $operation): int => (int) $operation['quantity'], $successful)),
        'successfulLines' => array_sum(array_map(static fn (array $operation): int => (int) $operation['lineCount'], $successful)),
        'failureKinds' => $failureKinds,
        'attemptCount' => $attemptCount,
        'retryCount' => $retryCount,
        'retryMs' => round($retryMs, 3),
        'attemptsPerSuccessfulOperation' => count($successful) === 0 ? null : round($attemptCount / count($successful), 3),
        'goodputPerSecond' => $wallMs <= 0.0 ? null : round(count($successful) / ($wallMs / 1000.0), 3),
        'operationLatencyMs' => distribution($latencies),
        'firstAttemptMs' => distribution($firstAttempts),
        'transactionMsEstimate' => distribution($transactionEstimates),
        'sql' => array_map(static fn (int|float $value): int|float => is_float($value) ? round($value, 3) : $value, $metrics),
        'transactionControlCount' => $transactionControlCount,
        'transactionControlMs' => round($transactionControlMs, 3),
    ];
}

/** @param list<array<string,mixed>> $operations @return array<string,int> */
function productLineCounts(array $operations): array
{
    $counts = [];
    foreach ($operations as $operation) {
        foreach (($operation['productIds'] ?? []) as $productId) {
            if (!is_int($productId)) {
                throw new RuntimeException('Operation record lacks integer productIds');
            }
            $key = (string) $productId;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
    }
    ksort($counts, SORT_NUMERIC);
    return $counts;
}

/** @param list<array<string,mixed>> $workers @return list<array<string,mixed>> */
function operationRecords(array $workers): array
{
    $operations = [];
    foreach ($workers as $worker) {
        foreach (($worker['operations'] ?? []) as $operation) {
            $operations[] = $operation;
        }
    }
    usort($operations, static fn (array $a, array $b): int => ((int) $a['operation']) <=> ((int) $b['operation']));
    return $operations;
}

/** @param list<array<string,mixed>> $workers @return list<array<string,mixed>> */
function summarizeWorkers(array $workers): array
{
    $summaries = [];
    foreach ($workers as $worker) {
        $operations = $worker['operations'] ?? [];
        $successful = count(array_filter($operations, static fn (array $operation): bool => (bool) $operation['success']));
        $latencies = array_map(static fn (array $operation): float => (float) $operation['operationMs'], $operations);
        $summaries[] = [
            'worker' => $worker['worker'],
            'backendPid' => $worker['backendPid'] ?? null,
            'workerOutcome' => $worker['workerOutcome'],
            'operationsObserved' => count($operations),
            'operationsSucceeded' => $successful,
            'latencyMs' => distribution($latencies),
            'metrics' => $worker['metrics'] ?? null,
        ];
    }
    return $summaries;
}

/** @param list<float> $values @return array<string,float|null> */
function distribution(array $values): array
{
    if ($values === []) {
        return ['count' => 0, 'mean' => null, 'p50' => null, 'p95' => null, 'p99' => null, 'max' => null];
    }
    sort($values);
    return [
        'count' => count($values),
        'mean' => round(array_sum($values) / count($values), 3),
        'p50' => round(percentile($values, 0.50), 3),
        'p95' => round(percentile($values, 0.95), 3),
        'p99' => round(percentile($values, 0.99), 3),
        'max' => round(max($values), 3),
    ];
}

/** @param list<float> $values */
function percentile(array $values, float $quantile): float
{
    $index = (int) ceil($quantile * count($values)) - 1;
    return $values[max(0, min(count($values) - 1, $index))];
}

/** @param array<string,mixed> $before @param array<string,mixed> $after @param array<string,mixed> $aggregate */
function validateCoordinationState(array $before, array $after, array $aggregate): array
{
    $expectedOrders = (int) $aggregate['operationsSucceeded'];
    $expectedQuantity = (int) $aggregate['successfulQuantity'];
    $expectedLines = (int) $aggregate['successfulLines'];
    $observedOrders = (int) $after['orders']['orders'] - (int) $before['orders']['orders'];
    $observedQuantity = (int) $after['lines']['quantity'] - (int) $before['lines']['quantity'];
    $observedLines = (int) $after['lines']['lines'] - (int) $before['lines']['lines'];
    $observedMovements = (int) $after['movements']['movements'] - (int) $before['movements']['movements'];
    $reservedDelta = (int) $after['stock']['reserved'] - (int) $before['stock']['reserved'];
    $distinctReferences = (int) $after['orders']['distinct_references'] - (int) $before['orders']['distinct_references'];

    return [
        'ordersDelta' => $observedOrders,
        'expectedOrders' => $expectedOrders,
        'ordersMatch' => $observedOrders === $expectedOrders,
        'quantityDelta' => $observedQuantity,
        'expectedQuantity' => $expectedQuantity,
        'quantityMatch' => $observedQuantity === $expectedQuantity,
        'linesDelta' => $observedLines,
        'expectedLines' => $expectedLines,
        'linesMatch' => $observedLines === $expectedLines,
        'movementDelta' => $observedMovements,
        'movementMatch' => $observedMovements === $expectedLines,
        'reservedDelta' => $reservedDelta,
        'reservedMatchesQuantity' => $reservedDelta === $expectedQuantity,
        'distinctReferencesMatch' => $distinctReferences === $expectedOrders,
        'reservedWithinOnHand' => (bool) $after['stock']['reserved_within_on_hand'],
    ];
}

function cleanupRuntimeDirectory(string $runtimeDir): void
{
    foreach (glob($runtimeDir . '/*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if (is_dir($runtimeDir)) {
        rmdir($runtimeDir);
    }
}

function elapsed(float $start): float
{
    return (microtime(true) - $start) * 1000.0;
}

function cpuMs(): float
{
    return resourceUsageMs(getrusage()) + resourceUsageMs(getrusage(COORDINATION_RUSAGE_CHILDREN));
}

/** @param array<string,int> $usage */
function resourceUsageMs(array $usage): float
{
    return (($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000.0)
        + (($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000.0);
}

function cpuCoreCount(): ?int
{
    $lines = @file('/proc/cpuinfo', FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) {
        return null;
    }
    $count = 0;
    foreach ($lines as $line) {
        if (str_starts_with($line, 'processor')) {
            $count++;
        }
    }
    return $count > 0 ? $count : null;
}

function postgresqlVersion(): string
{
    try {
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        $pdo = new PDO(
            $dsn,
            getenv('HEAVY_WORLD_USER') ?: 'heavy',
            getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $version = $pdo->query('SHOW server_version');
        return is_object($version) ? (string) $version->fetchColumn() : 'unknown';
    } catch (Throwable) {
        return 'unknown';
    }
}

/** @return array<string,string> */
function postgresqlSettings(): array
{
    try {
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        $pdo = new PDO(
            $dsn,
            getenv('HEAVY_WORLD_USER') ?: 'heavy',
            getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $settings = [];
        foreach (['deadlock_timeout', 'lock_timeout', 'statement_timeout', 'default_transaction_isolation'] as $name) {
            $statement = $pdo->query('SHOW ' . $name);
            $settings[$name] = $statement === false ? 'unknown' : (string) $statement->fetchColumn();
        }
        return $settings;
    } catch (Throwable) {
        return [];
    }
}

/** @return array<string,string> */
function composerDependencyRevisions(): array
{
    $lock = dirname(__DIR__) . '/composer.lock';
    if (!is_file($lock)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($lock), true);
    if (!is_array($decoded)) {
        return [];
    }
    $versions = [];
    foreach (array_merge($decoded['packages'] ?? [], $decoded['packages-dev'] ?? []) as $package) {
        if (is_array($package) && isset($package['name'], $package['version'])) {
            $versions[(string) $package['name']] = (string) $package['version'];
        }
    }
    ksort($versions);
    return $versions;
}
