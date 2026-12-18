<?php

declare(strict_types=1);

$file = $argv[1] ?? null;
if (!is_string($file) || !is_file($file)) {
    fwrite(STDERR, "usage: php tests/assert-coordination-tax.php ARTIFACT\n");
    exit(2);
}

$decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$artifact = asArray($decoded, 'artifact');
requireCondition(asInt($artifact['schemaVersion'] ?? null, 'schemaVersion') === 1, 'unsupported schema version');
requireCondition(asString($artifact['experiment'] ?? null, 'experiment') === 'coordination-tax', 'wrong experiment');
$protocol = asArray($artifact['protocol'] ?? null, 'protocol');
$environment = asArray($artifact['environment'] ?? null, 'environment');
requireCondition(asString($environment['php'] ?? null, 'php') === PHP_VERSION, 'PHP version mismatch');
asString($environment['postgresql'] ?? null, 'postgresql');
asArray($environment['dependencies'] ?? null, 'dependencies');
requireCondition(asInt($environment['cpuCores'] ?? null, 'cpuCores') > 0, 'missing CPU core evidence');
$postgresqlSettings = asArray($environment['postgresqlSettings'] ?? null, 'postgresqlSettings');
foreach (['deadlock_timeout', 'lock_timeout', 'statement_timeout', 'default_transaction_isolation'] as $setting) {
    asString($postgresqlSettings[$setting] ?? null, $setting);
}
$cells = asArray($artifact['cells'] ?? null, 'cells');
requireCondition($cells !== [], 'artifact contains no cells');
$controlledWorkMs = asFloat($protocol['controlledWorkMs'] ?? null, 'controlledWorkMs');
requireCondition(asInt($protocol['operationSeed'] ?? null, 'operationSeed') !== 0, 'operation seed must be non-zero');

$groups = [];
$distributions = [];
$variants = [];
$workShapes = [];
$deadlockAttempts = 0;

foreach ($cells as $cellValue) {
    $cell = asArray($cellValue, 'cell');
    $group = asString($cell['group'] ?? null, 'group');
    $distributionName = asString($cell['distribution'] ?? null, 'distribution');
    $workShape = asString($cell['workShape'] ?? null, 'workShape');
    $variant = asString($cell['variant'] ?? null, 'variant');
    $retryPolicy = asString($cell['retryPolicy'] ?? null, 'retryPolicy');
    $cellId = asString($cell['cellId'] ?? null, 'cellId');
    $workerCount = asInt($cell['workerCount'] ?? null, 'workerCount');
    $maxAttempts = asInt($cell['maxAttempts'] ?? null, 'maxAttempts');
    asInt($cell['executionIndex'] ?? null, 'executionIndex');
    asInt($cell['repetition'] ?? null, 'repetition');
    requireCondition($workerCount >= 1, $cellId . ' has no workers');
    requireCondition($maxAttempts >= 1, $cellId . ' has invalid maxAttempts');
    requireCondition(asFloat($cell['wallMs'] ?? null, 'wallMs') > 0.0, $cellId . ' has no wall time');

    $groups[$group] = true;
    $distributions[$distributionName] = true;
    $variants[$variant] = true;
    $workShapes[$workShape] = true;

    $aggregate = asArray($cell['aggregate'] ?? null, 'aggregate');
    $planned = asInt($aggregate['operationsPlanned'] ?? null, 'operationsPlanned');
    $observed = asInt($aggregate['operationsObserved'] ?? null, 'operationsObserved');
    $succeeded = asInt($aggregate['operationsSucceeded'] ?? null, 'operationsSucceeded');
    $failed = asInt($aggregate['operationsFailed'] ?? null, 'operationsFailed');
    $attemptCount = asInt($aggregate['attemptCount'] ?? null, 'attemptCount');
    $retryCount = asInt($aggregate['retryCount'] ?? null, 'retryCount');
    requireCondition($planned > 0, $cellId . ' planned no operations');
    requireCondition($observed === $planned, $cellId . ' lost operations');
    requireCondition($succeeded + $failed === $observed, $cellId . ' outcome accounting mismatch');
    $failureKinds = asArray($aggregate['failureKinds'] ?? null, 'failureKinds');
    $failureTotal = 0;
    foreach ($failureKinds as $count) {
        $failureTotal += asInt($count, 'failure count');
    }
    requireCondition($failureTotal === $failed, $cellId . ' failure-kind accounting mismatch');
    requireCondition($attemptCount >= $observed, $cellId . ' attempt accounting mismatch');
    requireCondition($retryCount === $attemptCount - $observed, $cellId . ' retry accounting mismatch');
    $productLineCounts = asArray($aggregate['productLineCounts'] ?? null, 'productLineCounts');
    $productLineTotal = 0;
    foreach ($productLineCounts as $count) {
        $count = asInt($count, 'product line count');
        requireCondition($count > 0, $cellId . ' invalid product line count');
        $productLineTotal += $count;
    }
    requireCondition(asInt($aggregate['operationsRecoveredByRetry'] ?? null, 'operationsRecoveredByRetry') >= 0, $cellId . ' invalid recovered count');
    requireCondition(asInt($aggregate['operationsFailedAfterRetries'] ?? null, 'operationsFailedAfterRetries') >= 0, $cellId . ' invalid failed-after-retry count');
    $cellDeadlockAttempts = asInt($aggregate['deadlockAttempts'] ?? null, 'deadlockAttempts');
    requireCondition($cellDeadlockAttempts >= 0, $cellId . ' invalid deadlock attempts');
    if ($retryPolicy === 'deadlock-retry' && $cellDeadlockAttempts > 0) {
        requireCondition($retryCount > 0, $cellId . ' deadlocks must produce retry attempts under the retry policy');
    }
    requireCondition(asInt($aggregate['serializationFailureAttempts'] ?? null, 'serializationFailureAttempts') >= 0, $cellId . ' invalid serialization attempts');
    requireCondition(asFloat($aggregate['goodputPerSecond'] ?? null, 'goodput') > 0.0, $cellId . ' has no goodput');
    assertDistribution(asArray($aggregate['operationLatencyMs'] ?? null, 'operation latency'), $observed, $cellId);
    assertDistribution(asArray($aggregate['firstAttemptMs'] ?? null, 'first attempt latency'), $observed, $cellId);
    assertDistribution(asArray($aggregate['transactionMsEstimate'] ?? null, 'transaction estimate'), $observed, $cellId);
    $sql = asArray($aggregate['sql'] ?? null, 'sql metrics');
    requireCondition(asInt($sql['criticalStatementCount'] ?? null, 'critical statements') > 0, $cellId . ' has no critical statements');
    requireCondition(asFloat($sql['criticalStatementMs'] ?? null, 'critical statement ms') >= 0.0, $cellId . ' invalid SQL duration');
    requireCondition(asInt($aggregate['transactionControlCount'] ?? null, 'transaction control count') > 0, $cellId . ' has no transaction control');

    $validation = asArray($cell['validation'] ?? null, 'validation');
    foreach (['ordersMatch', 'quantityMatch', 'linesMatch', 'movementMatch', 'reservedMatchesQuantity', 'distinctReferencesMatch', 'reservedWithinOnHand'] as $key) {
        requireCondition(asBool($validation[$key] ?? null, $key), $cellId . ' failed ' . $key);
    }

    $workers = asArray($cell['workers'] ?? null, 'workers');
    requireCondition(count($workers) === $workerCount, $cellId . ' worker count mismatch');
    $workerOperations = 0;
    foreach ($workers as $workerValue) {
        $worker = asArray($workerValue, 'worker');
        requireCondition(asString($worker['workerOutcome'] ?? null, 'workerOutcome') === 'completed', $cellId . ' worker failed');
        requireCondition(!array_key_exists('processStderr', $worker), $cellId . ' worker wrote stderr');
        $workerObserved = asInt($worker['operationsObserved'] ?? null, 'worker operations');
        $workerOperations += $workerObserved;
        assertDistribution(asArray($worker['latencyMs'] ?? null, 'worker latency'), $workerObserved, $cellId);
    }
    requireCondition($workerOperations === $observed, $cellId . ' worker operation total mismatch');

    $operations = asArray($cell['operations'] ?? null, 'operations');
    requireCondition(count($operations) === $observed, $cellId . ' operation record count mismatch');
    $expectedOperation = 0;
    $insideWork = 0.0;
    $outsideWork = 0.0;
    $operationLineTotal = 0;
    foreach ($operations as $operationValue) {
        $operation = asArray($operationValue, 'operation');
        requireCondition(asInt($operation['operation'] ?? null, 'operation index') === $expectedOperation, $cellId . ' operation sequence mismatch');
        $expectedOperation++;
        asBool($operation['success'] ?? null, 'operation success');
        $attempts = asArray($operation['attempts'] ?? null, 'attempts');
        $operationAttemptCount = asInt($operation['attemptCount'] ?? null, 'operation attempts');
        requireCondition($operationAttemptCount === count($attempts), $cellId . ' operation attempt count mismatch');
        requireCondition(asInt($operation['retryCount'] ?? null, 'operation retries') === $operationAttemptCount - 1, $cellId . ' operation retry count mismatch');
        requireCondition($operationAttemptCount <= $maxAttempts, $cellId . ' retry limit violated');
        $lineCount = asInt($operation['lineCount'] ?? null, 'lineCount');
        $operationLineTotal += $lineCount;
        $productIds = asArray($operation['productIds'] ?? null, 'productIds');
        requireCondition(count($productIds) === $lineCount, $cellId . ' product id count mismatch');
        foreach ($productIds as $productId) {
            requireCondition(is_int($productId) && $productId > 0, $cellId . ' invalid product id');
        }
        $firstAttemptMs = asFloat($operation['firstAttemptMs'] ?? null, 'firstAttemptMs');
        $transactionMs = asFloat($operation['transactionMsEstimate'] ?? null, 'transactionMsEstimate');
        requireCondition($firstAttemptMs >= 0.0, $cellId . ' negative first attempt');
        requireCondition($transactionMs >= $firstAttemptMs - 0.002, $cellId . ' transaction duration mismatch');
        $attemptSum = 0.0;
        foreach ($attempts as $attemptValue) {
            $attempt = asArray($attemptValue, 'attempt');
            $attemptSum += asFloat($attempt['durationMs'] ?? null, 'attempt duration');
            if (($attempt['sqlstate'] ?? null) === '40P01') {
                $deadlockAttempts++;
            }
        }
        requireCondition(abs($attemptSum - $transactionMs) < 0.01, $cellId . ' attempt sum mismatch');
        $insideWork += asFloat($operation['insideWorkMs'] ?? null, 'insideWorkMs');
        $outsideWork += asFloat($operation['outsideWorkMs'] ?? null, 'outsideWorkMs');
    }
    requireCondition($operationLineTotal === $productLineTotal, $cellId . ' product frequency total mismatch');
    if ($distributionName === 'popular') {
        rsort($productLineCounts);
        $popularLines = (int) ($productLineCounts[0] ?? 0) + (int) ($productLineCounts[1] ?? 0);
        $expectedPopularLines = (int) round($planned * 0.8);
        requireCondition($popularLines === $expectedPopularLines, $cellId . ' popular product frequency mismatch');
    }
    if ($distributionName === 'hot') {
        requireCondition(count($productLineCounts) === 1 && (int) array_values($productLineCounts)[0] === $planned, $cellId . ' hot product frequency mismatch');
    }
    if ($distributionName === 'uniform') {
        $frequencyValues = array_map('intval', array_values($productLineCounts));
        requireCondition(max($frequencyValues) - min($frequencyValues) <= 1, $cellId . ' uniform product frequency spread mismatch');
    }
    if ($distributionName === 'pair-hot') {
        $frequencyValues = array_map('intval', array_values($productLineCounts));
        requireCondition(count($frequencyValues) === 2 && $frequencyValues[0] === $planned && $frequencyValues[1] === $planned, $cellId . ' pair-hot product frequency mismatch');
    }
    if ($workShape === 'inside' && $controlledWorkMs > 0.0) {
        requireCondition($insideWork > 0.0, $cellId . ' did not measure inside-transaction work');
    }
    if ($workShape === 'outside' && $controlledWorkMs > 0.0) {
        requireCondition($outsideWork > 0.0, $cellId . ' did not measure outside-transaction work');
    }

    $monitor = asArray($cell['monitor'] ?? null, 'monitor');
    requireCondition(abs(asFloat($monitor['sampleIntervalMs'] ?? null, 'sampleIntervalMs') - 5.0) < 0.001, $cellId . ' wrong monitor interval');
    requireCondition(asInt($monitor['sampleCount'] ?? null, 'sampleCount') >= 0, $cellId . ' invalid monitor sample count');
    requireCondition(asInt($monitor['lockWaitBackendSamples'] ?? null, 'lockWaitBackendSamples') >= 0, $cellId . ' invalid lock samples');
    asArray($monitor['waitEvents'] ?? null, 'waitEvents');
}

foreach (['distribution', 'architecture', 'retry'] as $group) {
    requireCondition(isset($groups[$group]), 'missing group ' . $group);
}
foreach (['uniform', 'popular', 'hot', 'pair-hot'] as $distributionName) {
    requireCondition(isset($distributions[$distributionName]), 'missing distribution ' . $distributionName);
}
foreach (['t1', 't2', 't3'] as $variant) {
    requireCondition(isset($variants[$variant]), 'missing transaction variant ' . $variant);
}
foreach (['baseline', 'outside', 'inside'] as $shape) {
    requireCondition(isset($workShapes[$shape]), 'missing work shape ' . $shape);
}
requireCondition($deadlockAttempts > 0, 'the pair-hot retry workload did not exercise PostgreSQL deadlocks');

echo 'coordination-tax artifact ok: ' . count($cells) . " cells\n";

/** @return array<array-key,mixed> */
function asArray(mixed $value, string $label): array
{
    if (!is_array($value)) {
        throw new RuntimeException('Invalid or missing array: ' . $label);
    }
    return $value;
}

function asString(mixed $value, string $label): string
{
    if (!is_string($value) || $value === '') {
        throw new RuntimeException('Invalid or missing string: ' . $label);
    }
    return $value;
}

function asInt(mixed $value, string $label): int
{
    if (!is_int($value)) {
        throw new RuntimeException('Invalid or missing integer: ' . $label);
    }
    return $value;
}

function asFloat(mixed $value, string $label): float
{
    if (!is_float($value) && !is_int($value)) {
        throw new RuntimeException('Invalid or missing number: ' . $label);
    }
    return (float) $value;
}

function asBool(mixed $value, string $label): bool
{
    if (!is_bool($value)) {
        throw new RuntimeException('Invalid or missing boolean: ' . $label);
    }
    return $value;
}

function requireCondition(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<array-key,mixed> $distribution */
function assertDistribution(array $distribution, int $expectedCount, string $cellId): void
{
    requireCondition(asInt($distribution['count'] ?? null, 'distribution count') === $expectedCount, $cellId . ' distribution count mismatch');
    $p50 = asFloat($distribution['p50'] ?? null, 'p50');
    $p95 = asFloat($distribution['p95'] ?? null, 'p95');
    $p99 = asFloat($distribution['p99'] ?? null, 'p99');
    $max = asFloat($distribution['max'] ?? null, 'max');
    requireCondition(asFloat($distribution['mean'] ?? null, 'mean') >= 0.0, $cellId . ' negative mean');
    requireCondition($p50 <= $p95 && $p95 <= $p99 && $p99 <= $max, $cellId . ' inconsistent latency distribution');
}
