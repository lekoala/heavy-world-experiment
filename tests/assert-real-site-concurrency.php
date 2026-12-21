<?php

declare(strict_types=1);

$file = $argv[1] ?? null;
if (!is_string($file) || !is_file($file)) {
    fwrite(STDERR, "usage: php tests/assert-real-site-concurrency.php <artifact.json>\n");
    exit(2);
}

$artifact = json_decode((string) file_get_contents($file), true);
if (!is_array($artifact)) {
    fwrite(STDERR, "invalid JSON artifact\n");
    exit(1);
}

$failures = [];
function rsAssert(bool $condition, string $message, array &$failures): void
{
    if (!$condition) {
        $failures[] = $message;
    }
}

$suite = (string) ($artifact['suite'] ?? '');
rsAssert(in_array($suite, ['real-site-concurrency', 'real-workload-transfer', 'kaly-portability', 'kaly-portability-static', 'kaly-portability-fpm-static-control', 'native-runtime-economics'], true), 'suite identity mismatch', $failures);
$expectedPhase = match ($suite) {
    'real-workload-transfer' => 'phase-d2-real-workload-transfer',
    'kaly-portability' => 'phase-e-application-portability',
    'kaly-portability-static' => 'phase-e-application-portability-static-control',
    'kaly-portability-fpm-static-control' => 'phase-e-application-portability-fpm-static-control',
    'native-runtime-economics' => 'phase-f-native-runtime-economics',
    default => 'phase-d1-blocking-application-work-transfer',
};
rsAssert(($artifact['phase'] ?? null) === $expectedPhase, 'phase identity mismatch', $failures);
rsAssert(version_compare((string) ($artifact['environment']['php'] ?? '0'), '8.6.0', '>='), 'artifact was not produced on PHP 8.6+', $failures);
rsAssert(str_starts_with((string) ($artifact['environment']['postgres'] ?? ''), '18.'), 'artifact was not produced against PostgreSQL 18', $failures);

$dependencies = $artifact['environment']['dependencies'] ?? [];
$expectedDependencies = [
    'bootgly/bootgly' => ['v1.5.3', '5735420bf619266a85f742c9f2a9fc03063d7a31'],
    'amphp/http-server' => ['v3.4.10', 'cb929c33d7413d824dd17023c3e8f22c46c77667'],
    'kinetis/persistence' => ['v1.9.1', 'f4cc6dafedfbfa074b21a2ceb323b0966bc6098c'],
    'hiblaphp/http-server' => ['1.0.0-beta.1', '8639d84a2edbc6a681aee80bd3de2b3807e1bc88'],
    'hiblaphp/postgres' => ['1.0.0-beta.5', 'b350a21881d71f37b4c16f8905779f839db3e97a'],
];
foreach ($expectedDependencies as $package => [$version, $reference]) {
    rsAssert(($dependencies[$package]['version'] ?? null) === $version, $package . ' version is not pinned to ' . $version, $failures);
    rsAssert(($dependencies[$package]['reference'] ?? null) === $reference, $package . ' source revision mismatch', $failures);
}

if (in_array($suite, ['kaly-portability', 'kaly-portability-static', 'kaly-portability-fpm-static-control', 'native-runtime-economics'], true)) {
    $expectedKalyDependencies = [
        'lekoala/kaly' => ['0.21.0', '3f641d54b3f3a78b9ff3b6b627cdcf0643de1642'],
        'lekoala/kaly-contracts' => ['1.2.0', '2ae81bc563a667806b238629fa09788deea926e8'],
        'lekoala/kaly-di' => ['0.8.1', '53926442ce2d468afa27bc89d4c33d27419043b8'],
        'nyholm/psr7' => ['1.8.3', '26c1581611614447a5ff753a450390a23f3e323e'],
    ];
    foreach ($expectedKalyDependencies as $package => [$version, $reference]) {
        rsAssert(($dependencies[$package]['version'] ?? null) === $version, $package . ' version is not pinned to ' . $version, $failures);
        rsAssert(($dependencies[$package]['reference'] ?? null) === $reference, $package . ' source revision mismatch', $failures);
    }
}

$config = is_array($artifact['configuration'] ?? null) ? $artifact['configuration'] : [];
$runtimes = is_array($config['runtimes'] ?? null) ? $config['runtimes'] : [];
$workloads = is_array($config['workloads'] ?? null) ? $config['workloads'] : [];
$concurrencies = is_array($config['concurrencies'] ?? null) ? $config['concurrencies'] : [];
$repetitions = (int) ($config['repetitions'] ?? 0);
$samples = is_array($artifact['samples'] ?? null) ? $artifact['samples'] : [];
$expectedRuntimes = match ($suite) {
    'real-workload-transfer' => ['fpm-pdo@4', 'bootgly-pdo@4', 'fpm-pdo@32', 'bootgly-pdo@32', 'amphp-pdo', 'amphp-kinetis', 'hibla'],
    'kaly-portability', 'kaly-portability-static' => ['hibla', 'kaly-fpm-pdo@4', 'kaly-fpm-pdo@32', 'kaly-hibla-pdo', 'kaly-hibla-pg'],
    'kaly-portability-fpm-static-control' => ['fpm-pdo@4', 'fpm-pdo@32'],
    'native-runtime-economics' => ['kaly-native-pdo', 'kaly-bootgly-pdo', 'kaly-bootgly-pdo@4', 'kaly-hibla-pdo', 'kaly-fpm-pdo@4'],
    default => ['fpm-pdo', 'bootgly-pdo', 'amphp-pdo', 'amphp-kinetis', 'hibla'],
};
rsAssert($runtimes === $expectedRuntimes, 'runtime matrix mismatch', $failures);
$expectedWorkloads = match ($suite) {
    'real-workload-transfer', 'kaly-portability' => ['mixed'],
    'kaly-portability-static', 'kaly-portability-fpm-static-control' => ['static'],
    'native-runtime-economics' => ['static', 'read', 'wait'],
    default => ['static', 'read', 'write', 'wait'],
};
rsAssert($workloads === $expectedWorkloads, 'workload matrix mismatch', $failures);
rsAssert($concurrencies !== [], 'missing concurrency matrix', $failures);
$configuredWorkers = $config['phpWorkers'] ?? null;
if (in_array($suite, ['real-workload-transfer', 'kaly-portability', 'kaly-portability-static', 'kaly-portability-fpm-static-control', 'native-runtime-economics'], true)) {
    $fourWorkerRuntimes = match ($suite) {
        'real-workload-transfer' => ['fpm-pdo@4', 'bootgly-pdo@4'],
        'kaly-portability-fpm-static-control' => ['fpm-pdo@4'],
        'native-runtime-economics' => ['kaly-bootgly-pdo@4', 'kaly-fpm-pdo@4'],
        default => ['kaly-fpm-pdo@4'],
    };
    $thirtyTwoWorkerRuntimes = match ($suite) {
        'real-workload-transfer' => ['fpm-pdo@32', 'bootgly-pdo@32'],
        'kaly-portability-fpm-static-control' => ['fpm-pdo@32'],
        'native-runtime-economics' => [],
        default => ['kaly-fpm-pdo@32'],
    };
    foreach ($fourWorkerRuntimes as $runtime) {
        rsAssert(($configuredWorkers[$runtime] ?? null) === 4, $runtime . ' worker budget is not four', $failures);
    }
    foreach ($thirtyTwoWorkerRuntimes as $runtime) {
        rsAssert(($configuredWorkers[$runtime] ?? null) === 32, $runtime . ' worker budget is not thirty-two', $failures);
    }
    rsAssert(($config['serverCpus'] ?? null) === '1', 'server CPU budget is not one core', $failures);
    rsAssert(($config['mixedRequestDistribution'] ?? null) === ['read' => 60, 'catalog' => 20, 'report' => 10, 'checkout' => 10], 'mixed workload distribution mismatch', $failures);
    rsAssert(($config['checkoutStatementsPerRequest'] ?? null) === 5, 'checkout statement count mismatch', $failures);
    rsAssert(($config['checkoutLinesPerOrder'] ?? null) === 2, 'checkout line cardinality mismatch', $failures);
} elseif (is_array($configuredWorkers)) {
    rsAssert(array_values(array_unique(array_map('intval', $configuredWorkers))) === [1], 'PHP worker count is not exactly one', $failures);
} else {
    rsAssert($configuredWorkers === 1, 'legacy PHP worker count is not exactly one', $failures);
}
rsAssert(($config['writeStatementsPerRequest'] ?? null) === 2, 'write statement count mismatch', $failures);
rsAssert(($config['amphpTcpNoDelay'] ?? null) === true, 'amphp TCP_NODELAY configuration missing', $failures);
rsAssert(($config['hiblaStatementCache'] ?? null) === true, 'Hibla statement-cache configuration missing', $failures);
rsAssert(($config['cliOpcacheEnabled'] ?? null) === true, 'CLI OPcache configuration missing', $failures);
rsAssert(($config['jit'] ?? null) === 'disabled', 'JIT is not disabled', $failures);
rsAssert(($config['zendAssertions'] ?? null) === '-1', 'zend.assertions is not disabled', $failures);
rsAssert(count($samples) === count($runtimes) * count($workloads) * count($concurrencies) * $repetitions, 'sample count does not match the exact matrix', $failures);

$seen = [];
foreach ($samples as $sample) {
    if (!is_array($sample)) {
        rsAssert(false, 'non-object sample', $failures);
        continue;
    }
    $key = implode(':', [
        (string) ($sample['runtime'] ?? '?'),
        (string) ($sample['workload'] ?? '?'),
        (string) ($sample['concurrency'] ?? '?'),
        (string) ($sample['repetition'] ?? '?'),
    ]);
    rsAssert(!isset($seen[$key]), 'duplicate sample cell: ' . $key, $failures);
    $seen[$key] = true;

    rsAssert(in_array($sample['runtime'] ?? null, $runtimes, true), 'unknown runtime in sample: ' . $key, $failures);
    rsAssert(in_array($sample['workload'] ?? null, $workloads, true), 'unknown workload in sample: ' . $key, $failures);
    $sampleRuntime = (string) ($sample['runtime'] ?? '');
    $expectedSampleWorkers = 1;
    if (in_array($suite, ['real-workload-transfer', 'kaly-portability', 'kaly-portability-static', 'kaly-portability-fpm-static-control', 'native-runtime-economics'], true) && preg_match('/@(\d+)$/', $sampleRuntime, $workerMatches) === 1) {
        $expectedSampleWorkers = (int) $workerMatches[1];
    }
    rsAssert(($sample['phpWorkers'] ?? null) === $expectedSampleWorkers, 'sample worker count mismatch: ' . $key, $failures);
    if (in_array($sample['runtime'] ?? null, ['amphp-kinetis', 'hibla', 'kaly-hibla-pg'], true)) {
        rsAssert(($sample['poolWidth'] ?? null) === ($config['asyncPoolWidth'] ?? null), 'async pool width mismatch: ' . $key, $failures);
    } else {
        rsAssert(($sample['poolWidth'] ?? null) === null, 'blocking runtime unexpectedly declares an async pool: ' . $key, $failures);
    }

    rsAssert(($sample['correct'] ?? false) === true, 'sample is not correct: ' . $key . ' — ' . (string) ($sample['failure']['message'] ?? 'validation failure'), $failures);
    rsAssert(($sample['validation']['responsesExact'] ?? false) === true, 'exact response validation failed: ' . $key, $failures);
    rsAssert(($sample['validation']['externalWriteRowsExact'] ?? false) === true, 'external write-row validation failed: ' . $key, $failures);
    rsAssert(is_int($sample['externalState']['invalidOrders'] ?? null), 'missing invalid-order content count: ' . $key, $failures);
    rsAssert(is_int($sample['externalState']['invalidOrderLines'] ?? null), 'missing invalid-order-line content count: ' . $key, $failures);
    rsAssert(is_int($sample['externalState']['ordersWithoutExactlyOneLine'] ?? null), 'missing order-line cardinality count: ' . $key, $failures);
    rsAssert(($sample['validation']['architectureExact'] ?? false) === true, 'runtime architecture validation failed: ' . $key, $failures);
    rsAssert(($sample['load']['transportErrors'] ?? 1) === 0, 'transport errors present: ' . $key, $failures);
    rsAssert(($sample['load']['invalidResponses'] ?? 1) === 0, 'invalid responses present: ' . $key, $failures);
    rsAssert(($sample['load']['applicationErrors'] ?? 1) === 0, 'application errors present: ' . $key, $failures);
    rsAssert(($sample['load']['completedRequests'] ?? 0) === ($sample['load']['successfulRequests'] ?? -1), 'completed/successful response count mismatch: ' . $key, $failures);
    rsAssert(($sample['load']['throughputPerSecond'] ?? 0) > 0, 'throughput is not positive: ' . $key, $failures);
    rsAssert(($sample['server']['cpuMilliseconds'] ?? -1) >= 0, 'negative server CPU measurement: ' . $key, $failures);
    rsAssert(($sample['postgres']['cpuMilliseconds'] ?? -1) >= 0, 'negative PostgreSQL CPU measurement: ' . $key, $failures);
    rsAssert(($sample['server']['peakObservedRssBytes'] ?? 0) > 0, 'missing server memory measurement: ' . $key, $failures);
    rsAssert(($sample['server']['cgroupMemoryEndBytes'] ?? 0) > 0, 'missing server cgroup memory measurement: ' . $key, $failures);

    $runtimeBackends = $sample['databaseConnectionsAtEnd']['runtimeClientBackends'] ?? null;
    rsAssert(is_int($runtimeBackends), 'missing runtime database-connection count: ' . $key, $failures);
    rsAssert(is_int($sample['databaseConnectionsAtEnd']['fixtureBackendPid'] ?? null), 'missing fixture backend identity: ' . $key, $failures);
    rsAssert(is_numeric($sample['databaseConnectionsAtEnd']['sinceServerStartUnix'] ?? null), 'missing server-lifetime backend cutoff: ' . $key, $failures);
    if (($sample['workload'] ?? null) === 'static') {
        rsAssert($runtimeBackends === 0, 'static workload unexpectedly retained runtime database connections: ' . $key, $failures);
    } elseif ((in_array($sample['runtime'] ?? null, ['fpm-pdo', 'bootgly-pdo', 'amphp-pdo', 'kaly-bootgly-pdo', 'kaly-hibla-pdo', 'kaly-native-pdo'], true) || str_starts_with($sampleRuntime, 'fpm-pdo@') || str_starts_with($sampleRuntime, 'bootgly-pdo@') || str_starts_with($sampleRuntime, 'kaly-bootgly-pdo@') || str_starts_with($sampleRuntime, 'kaly-fpm-pdo@'))) {
        rsAssert(is_int($runtimeBackends) && $runtimeBackends >= 1 && $runtimeBackends <= (int) ($sample['phpWorkers'] ?? 1), 'blocking runtime database connections outside worker bounds: ' . $key, $failures);
    } else {
        rsAssert(is_int($runtimeBackends) && $runtimeBackends >= 1 && $runtimeBackends <= (int) ($config['asyncPoolWidth'] ?? 0), 'async runtime database-connection count outside declared pool bounds: ' . $key, $failures);
    }

    if (($sample['workload'] ?? null) === 'write') {
        rsAssert(($sample['externalState']['orders'] ?? -1) === ($sample['load']['successfulRequests'] ?? -2), 'write orders do not exactly match successful responses: ' . $key, $failures);
        rsAssert(($sample['externalState']['orderLines'] ?? -1) === ($sample['load']['successfulRequests'] ?? -2), 'write order lines do not exactly match successful responses: ' . $key, $failures);
    } elseif (in_array($sample['workload'] ?? null, ['checkout', 'mixed'], true)) {
        rsAssert(($sample['externalState']['orders'] ?? -1) === ($sample['load']['successfulCheckouts'] ?? -2), 'checkout orders do not exactly match successful responses: ' . $key, $failures);
        rsAssert(($sample['externalState']['orderLines'] ?? -1) === 2 * (int) ($sample['load']['successfulCheckouts'] ?? -2), 'checkout order lines do not exactly match successful responses: ' . $key, $failures);
        rsAssert(($sample['externalState']['stockUnitsDecremented'] ?? -1) === 3 * (int) ($sample['load']['successfulCheckouts'] ?? -2), 'checkout stock mutation does not exactly match successful responses: ' . $key, $failures);
        rsAssert(($sample['externalState']['productsWithStockDecremented'] ?? 0) > 0, 'checkout stock mutation did not touch any product rows: ' . $key, $failures);
        rsAssert(($sample['externalState']['productsWithStockDecremented'] ?? 1000000) <= 2 * (int) ($sample['load']['successfulCheckouts'] ?? 0), 'checkout touched more distinct product rows than line cardinality allows: ' . $key, $failures);
    }
    if (($sample['workload'] ?? null) === 'mixed') {
        $workloadCounts = is_array($sample['load']['workloadCounts'] ?? null) ? $sample['load']['workloadCounts'] : [];
        $successfulRequests = (int) ($sample['load']['successfulRequests'] ?? 0);
        rsAssert(array_sum(array_map('intval', $workloadCounts)) === $successfulRequests, 'mixed workload counts do not cover every successful response: ' . $key, $failures);
        $countTolerance = max(8, (int) ceil($successfulRequests * ($suite === 'kaly-portability' ? 0.05 : 0.03)));
        foreach (['read' => 0.60, 'catalog' => 0.20, 'report' => 0.10, 'checkout' => 0.10] as $endpoint => $share) {
            $expectedCount = $successfulRequests * $share;
            $actualCount = (int) ($workloadCounts[$endpoint] ?? -1000000);
            rsAssert(abs($actualCount - $expectedCount) <= $countTolerance, 'mixed workload ' . $endpoint . ' count outside measured distribution tolerance: ' . $key, $failures);
        }
    }
    if (!in_array($sample['workload'] ?? null, ['write', 'checkout', 'mixed'], true)) {
        rsAssert(($sample['externalState']['orders'] ?? -1) === 0, 'non-write sample left order rows: ' . $key, $failures);
        rsAssert(($sample['externalState']['orderLines'] ?? -1) === 0, 'non-write sample left order-line rows: ' . $key, $failures);
    }
}

foreach ($runtimes as $runtime) {
    foreach ($workloads as $workload) {
        foreach ($concurrencies as $concurrency) {
            for ($repetition = 1; $repetition <= $repetitions; $repetition++) {
                $key = $runtime . ':' . $workload . ':' . $concurrency . ':' . $repetition;
                rsAssert(isset($seen[$key]), 'missing exact matrix sample: ' . $key, $failures);
            }
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, "real-site-concurrency assertions failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "real-site-concurrency assertions passed\n";
