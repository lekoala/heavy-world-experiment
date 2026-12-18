<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$root = dirname(__DIR__, 3);
$options = getopt('', ['out::', 'strategies::']);
$out = (string) ($options['out'] ?? $root . '/benchmarks/results/runtime-shift-isolation.json');
$strategies = array_map('trim', explode(',', (string) ($options['strategies'] ?? 's1,s2,s3,s4')));

$sequence = [
    ['sequence' => 'A', 'workload' => 'w0', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'probe-a'],
    ['sequence' => 'B', 'workload' => 'w0', 'user' => 'user-b', 'org' => 'org-b', 'requestId' => 'probe-b'],
    ['sequence' => 'C', 'workload' => 'w0', 'user' => 'anonymous', 'org' => 'none', 'requestId' => 'probe-c'],
    ['sequence' => 'D', 'workload' => 'w5', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'probe-d'],
    ['sequence' => 'E', 'workload' => 'w0', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'probe-e'],
];

$spawn = static function (string $strategy) use ($root): array {
    $command = 'RUNTIME_SHIFT_STRATEGY=' . escapeshellarg($strategy) . ' '
        . escapeshellarg(PHP_BINARY) . ' -d zend.assertions=1 ' . escapeshellarg($root . '/experiments/runtime-shift/application/cli-worker.php');
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot spawn CLI worker');
    }
    return [$process, $pipes];
};

$roundTrip = static function (array $pipes, array $query): array {
    fwrite($pipes[0], json_encode($query, JSON_THROW_ON_ERROR) . "\n");
    fflush($pipes[0]);
    $line = fgets($pipes[1]);
    if (!is_string($line)) {
        throw new RuntimeException('Worker closed stdout');
    }
    $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded) || !isset($decoded['status'], $decoded['body'])) {
        throw new RuntimeException('Invalid worker response');
    }
    return $decoded;
};

$closeWorker = static function (array $pipes, mixed $process): void {
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
};

$postgresProbe = static function (): array {
    $pdo = PDO::connect(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $schema = getenv('RUNTIME_SHIFT_SCHEMA') ?: 'runtime_shift';
    $pdo->exec('SET search_path TO ' . $schema);
    $committedRows = (int) $pdo->query("SELECT count(*) FROM rs_orders WHERE reference = 'rs-fail-probe-d'")->fetchColumn();
    return [
        'reference' => 'rs-fail-probe-d',
        'externallyCommittedRows' => $committedRows,
    ];
};

$cells = [];
foreach ($strategies as $strategy) {
    [$process, $pipes] = $spawn($strategy);
    $responses = [];
    $postgresState = null;
    try {
        foreach ($sequence as $query) {
            $responses[] = $roundTrip($pipes, $query);
        }
        // Probe PostgreSQL through an independent connection while the worker
        // is still alive. This distinguishes committed database state from
        // state merely hidden inside an unfinished worker transaction.
        $postgresState = $postgresProbe();
    } finally {
        $closeWorker($pipes, $process);
    }

    $sameWorker = true;
    $firstPid = $responses[0]['body']['worker']['pid'] ?? null;
    $firstBoot = $responses[0]['body']['worker']['bootId'] ?? null;
    foreach ($responses as $response) {
        $worker = $response['body']['worker'] ?? [];
        if (($worker['pid'] ?? null) !== $firstPid || ($worker['bootId'] ?? null) !== $firstBoot) {
            $sameWorker = false;
        }
    }

    // Index responses explicitly by their request sequence rather than deriving
    // it from mutable identity fields (the negative control deliberately lies).
    $bySequence = [];
    foreach ($responses as $i => $response) {
        $bySequence[$sequence[$i]['sequence']] = $response;
    }

    $violations = [];
    $expectCorrect = $strategy !== 's2';
    $expected = [
        'A' => ['user-a', 'org-a', true, 200],
        'B' => ['user-b', 'org-b', false, 200],
        'C' => ['anonymous', 'none', false, 200],
        'D' => ['user-a', 'org-a', true, 500],
        'E' => ['user-a', 'org-a', true, 200],
    ];
    $usesResetLifecycle = in_array($strategy, ['s3', 's6'], true);
    $createsRetainedCallbacks = in_array($strategy, ['s2', 's3', 's6'], true);
    $sequencePosition = 0;
    foreach ($expected as $letter => [$user, $org, $permission, $status]) {
        $sequencePosition++;
        $response = $bySequence[$letter];
        $body = $response['body'];
        if (!$expectCorrect) {
            continue;
        }
        if (($body['observedIdentity']['user'] ?? null) !== $user || ($body['observedIdentity']['organization'] ?? null) !== $org) {
            $violations[] = $letter . ':identity';
        }
        if (($body['permissionOrder.read'] ?? null) !== $permission) {
            $violations[] = $letter . ':permission';
        }
        if (($response['status'] ?? null) !== $status) {
            $violations[] = $letter . ':status';
        }
        if (($body['transactionOpenAtEnd'] ?? true) !== false) {
            $violations[] = $letter . ':transaction-open';
        }
        if (($body['eventCount'] ?? 0) !== 1) {
            $violations[] = $letter . ':event-accumulation';
        }
        if (($body['cache']['catalog.banner'] ?? null) !== 'banner-for-' . $user . '@' . $org) {
            $violations[] = $letter . ':cache';
        }

        $beforeCallbacks = (int) ($body['retainedCallbacksBeforeReset'] ?? -1);
        $afterCallbacks = (int) ($body['retainedCallbacksAfterReset'] ?? -1);
        if ($usesResetLifecycle) {
            if ($beforeCallbacks !== 1 || $afterCallbacks !== 0) {
                $violations[] = $letter . ':callback-reset';
            }
        } elseif ($createsRetainedCallbacks || $beforeCallbacks !== 0 || $afterCallbacks !== 0) {
            $violations[] = $letter . ':callback-lifetime';
        }

        $staticBefore = $body['staticStateBeforeReset'] ?? [];
        $staticAfter = $body['staticState'] ?? [];
        if ($usesResetLifecycle) {
            if (($staticBefore['firstUser'] ?? null) !== $user
                || (int) ($staticBefore['writes'] ?? 0) !== 1
                || (int) ($staticBefore['totalWrites'] ?? 0) !== $sequencePosition
                || ($staticAfter['firstUser'] ?? null) !== null
                || ($staticAfter['lastUser'] ?? null) !== null
                || (int) ($staticAfter['writes'] ?? -1) !== 0
                || (($body['reset']['staticStateReset'] ?? false) !== true)) {
                $violations[] = $letter . ':static-reset';
            }
        } elseif ((int) ($staticAfter['totalWrites'] ?? -1) !== 0 || (int) ($staticAfter['writes'] ?? -1) !== 0) {
            $violations[] = $letter . ':static-lifetime';
        }
    }

    $negativeMechanismEvidence = null;
    $negativeEvidence = false;
    if (!$expectCorrect) {
        $negativeMechanismEvidence = [
            'identityLeak' => ($bySequence['B']['body']['observedIdentity']['user'] ?? null) === 'user-a',
            'permissionLeak' => ($bySequence['B']['body']['permissionOrder.read'] ?? null) === true,
            'cacheLeak' => ($bySequence['B']['body']['cache']['catalog.banner'] ?? null) === 'banner-for-user-a@org-a',
            'eventAccumulation' => ($bySequence['E']['body']['eventCount'] ?? 0) === 5,
            'callbackRetention' => ($bySequence['E']['body']['retainedCallbacksAfterReset'] ?? 0) === 5,
            'staticStateRetention' => (($bySequence['E']['body']['staticState']['firstUser'] ?? null) === 'user-a'
                && ($bySequence['E']['body']['staticState']['writes'] ?? 0) === 5
                && ($bySequence['E']['body']['staticState']['totalWrites'] ?? 0) === 5),
            'transactionLeftOpen' => ($bySequence['D']['body']['transactionOpenAtEnd'] ?? false) === true,
            'uncommittedWriteInvisibleExternally' => ($postgresState['externallyCommittedRows'] ?? -1) === 0,
        ];
        $negativeEvidence = !in_array(false, $negativeMechanismEvidence, true);
    }
    $applicationIds = array_values(array_unique(array_map(static fn(array $r): int => (int) ($r['body']['worker']['applicationId'] ?? 0), $responses)));
    $firstMemory = $responses[0]['body']['memory'] ?? [];
    $lastMemory = $responses[count($responses) - 1]['body']['memory'] ?? [];
    $memoryEvidence = [
        'firstPhpUsedBytes' => $firstMemory['phpUsedBytes'] ?? null,
        'lastPhpUsedBytes' => $lastMemory['phpUsedBytes'] ?? null,
        'phpUsedGrowthBytes' => is_int($firstMemory['phpUsedBytes'] ?? null) && is_int($lastMemory['phpUsedBytes'] ?? null)
            ? $lastMemory['phpUsedBytes'] - $firstMemory['phpUsedBytes']
            : null,
        'firstRssBytes' => $firstMemory['rssBytes'] ?? null,
        'lastRssBytes' => $lastMemory['rssBytes'] ?? null,
        'rssGrowthBytes' => is_int($firstMemory['rssBytes'] ?? null) && is_int($lastMemory['rssBytes'] ?? null)
            ? $lastMemory['rssBytes'] - $firstMemory['rssBytes']
            : null,
    ];
    $cells[] = [
        'strategy' => $strategy,
        'sameWorkerProof' => $sameWorker,
        'workerPid' => $firstPid,
        'applicationIds' => $applicationIds,
        'correct' => $expectCorrect ? ($sameWorker && $violations === []) : false,
        'violations' => $violations,
        'negativeControlFailedAsExpected' => $strategy !== 's2' ? null : $negativeEvidence,
        'negativeMechanismEvidence' => $negativeMechanismEvidence,
        'mechanismModes' => [
            'callbacks' => $createsRetainedCallbacks ? ($usesResetLifecycle ? 'created-and-reset' : 'created-without-reset') : 'not-created-by-design',
            'staticState' => $createsRetainedCallbacks ? ($usesResetLifecycle ? 'created-and-reset' : 'created-without-reset') : 'not-created-by-design',
        ],
        'postgresState' => $postgresState,
        'memoryEvidence' => $memoryEvidence,
        'responses' => $responses,
    ];
}

$artifact = [
    'suite' => 'runtime-shift-isolation',
    'generatedAt' => gmdate('c'),
    'php' => PHP_VERSION,
    'model' => 'one persistent CLI worker process per strategy; newline-delimited synthetic requests; PostgreSQL state through real PDO',
    'sequence' => $sequence,
    'cells' => $cells,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo 'wrote ' . $out . "\n";
