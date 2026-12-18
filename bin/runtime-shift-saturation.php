<?php

declare(strict_types=1);

/**
 * Continuous-load saturation probe. It compares lifecycle strategies only
 * inside the same server/runtime family and records throughput, latency,
 * errors and coarse process-tree resources while concurrency increases.
 *
 * Usage: php bin/runtime-shift-saturation.php [--duration=2] [--concurrencies=1,4,16] [--workloads=w0,w2,w3] [--repetitions=3] [--out=path]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$options = getopt('', ['duration::', 'concurrencies::', 'workloads::', 'repetitions::', 'out::']);
$durationSeconds = max(0.5, (float) ($options['duration'] ?? 2.0));
$concurrencies = array_values(array_filter(
    array_map(
        static fn(string $value): int => max(1, (int) trim($value)),
        explode(',', (string) ($options['concurrencies'] ?? '1,4,16')),
    ),
    static fn(int $value): bool => $value > 0,
));
$workloads = array_values(array_filter(
    array_map(
        static fn(string $value): string => trim($value),
        explode(',', (string) ($options['workloads'] ?? 'w0,w2,w3')),
    ),
    static fn(string $value): bool => $value !== '',
));
$repetitions = max(1, (int) ($options['repetitions'] ?? 3));
$out = (string) ($options['out'] ?? $root . '/benchmarks/results/runtime-shift-saturation.json');
$runtimeDir = $root . '/runtime/runtime-shift-saturation';
if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0777, true)) {
    throw new RuntimeException('Cannot create saturation runtime directory');
}

$franken = $root . '/runtime/bin/frankenphp-1.9.1-gnu';
$rr = $root . '/runtime/bin/rr';
if (!is_executable($franken) || !is_executable($rr)) {
    throw new RuntimeException('Missing runtime binaries; run bin/runtime-shift-download-runtimes.php');
}

$writeFile = static function (string $path, string $contents): void {
    if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0777, true)) {
        throw new RuntimeException('Cannot create directory for ' . $path);
    }
    file_put_contents($path, $contents);
};

$caddyConfig = static function (int $port) use ($root): string {
    $worker = $root . '/experiments/runtime-shift/application/franken-worker.php';
    $appRoot = $root . '/experiments/runtime-shift/application';
    return <<<CADDY
        {
            admin off
            frankenphp {
                worker {
                    file {$worker}
                    num 1
                }
                php_ini opcache.enable 1
                php_ini opcache.jit disable
                php_ini zend.assertions -1
            }
        }
        http://127.0.0.1:{$port} {
            root * {$appRoot}
            rewrite /franken-worker.php
            php_server
        }
        CADDY;
};

$rrConfig = static function (int $port, int $maxJobs) use ($root): string {
    $worker = $root . '/experiments/runtime-shift/application/rr-worker.php';
    return <<<YAML
        version: "3"
        server:
          command: "php8.4 -d opcache.enable_cli=1 -d opcache.jit=disable -d zend.assertions=-1 {$worker}"
        http:
          address: 127.0.0.1:{$port}
          pool:
            num_workers: 1
            max_jobs: {$maxJobs}
            allocate_timeout: 10s
            destroy_timeout: 10s
        logs:
          level: error
          mode: production
        YAML;
};

$writeFile($runtimeDir . '/Caddyfile-r3', $caddyConfig(19203));
$writeFile($runtimeDir . '/Caddyfile-r4', $caddyConfig(19204));
$writeFile($runtimeDir . '/rr-rebuilt.yaml', $rrConfig(19205, 1));
$writeFile($runtimeDir . '/rr-persistent.yaml', $rrConfig(19206, 0));

$runtimes = [
    'r3' => [
        'label' => 'FrankenPHP worker, application rebuilt per request',
        'family' => 'frankenphp',
        'strategy' => 's1',
        'port' => 19203,
        'command' => [$franken, 'run', '--adapter', 'caddyfile', '--config', $runtimeDir . '/Caddyfile-r3'],
    ],
    'r4' => [
        'label' => 'FrankenPHP worker, persistent application with reset',
        'family' => 'frankenphp',
        'strategy' => 's3',
        'port' => 19204,
        'command' => [$franken, 'run', '--adapter', 'caddyfile', '--config', $runtimeDir . '/Caddyfile-r4'],
    ],
    'r5' => [
        'label' => 'RoadRunner max_jobs=1',
        'family' => 'roadrunner',
        'strategy' => 's1',
        'port' => 19205,
        'command' => [$rr, 'serve', '-c', $runtimeDir . '/rr-rebuilt.yaml'],
    ],
    'r6' => [
        'label' => 'RoadRunner persistent worker',
        'family' => 'roadrunner',
        'strategy' => 's3',
        'port' => 19206,
        'command' => [$rr, 'serve', '-c', $runtimeDir . '/rr-persistent.yaml'],
    ],
];

$startProcess = static function (array $command, array $env, string $logPath) use ($root): array {
    $stdout = fopen($logPath, 'ab');
    if ($stdout === false) {
        throw new RuntimeException('Cannot open runtime log');
    }
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $stdout, 2 => $stdout], $pipes, $root, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start ' . implode(' ', $command));
    }
    $status = proc_get_status($process);
    return ['process' => $process, 'pid' => (int) $status['pid'], 'log' => $logPath];
};

$stopProcess = static function (array $started): void {
    if (!is_resource($started['process'])) {
        return;
    }
    proc_terminate($started['process'], SIGTERM);
    $deadline = microtime(true) + 3;
    while (microtime(true) < $deadline) {
        $status = proc_get_status($started['process']);
        if (!$status['running']) {
            break;
        }
        usleep(50000);
    }
    $status = proc_get_status($started['process']);
    if ($status['running']) {
        proc_terminate($started['process'], SIGKILL);
    }
    proc_close($started['process']);
};

$waitPort = static function (int $port): void {
    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($socket)) {
            fclose($socket);
            return;
        }
        usleep(50000);
    }
    throw new RuntimeException('Port ' . $port . ' did not accept connections');
};

$treePids = static function (array $rootPids): array {
    $rows = [];
    exec('ps -eo pid=,ppid= 2>/dev/null', $rows);
    $children = [];
    foreach ($rows as $row) {
        $parts = preg_split('/\s+/', trim($row));
        if (count($parts) >= 2) {
            $children[(int) $parts[1]][] = (int) $parts[0];
        }
    }
    $result = [];
    $stack = array_map('intval', $rootPids);
    while ($stack !== []) {
        $pid = array_pop($stack);
        if (isset($result[$pid])) {
            continue;
        }
        $result[$pid] = true;
        foreach ($children[$pid] ?? [] as $child) {
            $stack[] = $child;
        }
    }
    return array_keys($result);
};

$procStats = static function (array $rootPids) use ($treePids): array {
    $rss = 0;
    $jiffies = 0;
    foreach ($treePids($rootPids) as $pid) {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if (is_string($stat) && preg_match('/\)\s+(.*)$/', $stat, $matches)) {
            $fields = preg_split('/\s+/', trim($matches[1]));
            $jiffies += (int) ($fields[11] ?? 0) + (int) ($fields[12] ?? 0);
        }
        $status = @file_get_contents('/proc/' . $pid . '/status');
        if (is_string($status) && preg_match('/VmRSS:\s+(\d+)\s+kB/', $status, $matches)) {
            $rss += (int) $matches[1] * 1024;
        }
    }
    return ['rssBytes' => $rss, 'cpuJiffies' => $jiffies];
};

$percentile = static function (array $values, float $quantile): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $index = (int) ceil($quantile * count($values)) - 1;
    return (float) $values[max(0, min(count($values) - 1, $index))];
};

$systemCpuTimes = static function (): array {
    $line = strtok((string) file_get_contents('/proc/stat'), "\n");
    $fields = preg_split('/\s+/', trim((string) $line));
    if (!is_array($fields) || ($fields[0] ?? '') !== 'cpu') {
        return ['busy' => 0, 'total' => 0];
    }
    $values = array_map('intval', array_slice($fields, 1));
    $total = array_sum($values);
    $idle = (int) ($values[3] ?? 0) + (int) ($values[4] ?? 0);
    return ['busy' => $total - $idle, 'total' => $total];
};

$medianValues = static function (array $values): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $count = count($values);
    $middle = intdiv($count, 2);
    if (($count % 2) === 1) {
        return (float) $values[$middle];
    }
    return ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
};

$url = static function (int $port, string $workload, string $cellId, int $sequence): string {
    return 'http://127.0.0.1:'
    . $port
    . '/?'
    . http_build_query([
        'workload' => $workload,
        'user' => ($sequence % 2) === 0 ? 'user-a' : 'user-b',
        'org' => ($sequence % 2) === 0 ? 'org-a' : 'org-b',
        'sequence' => (string) $sequence,
        'requestId' => 'saturation-' . $cellId . '-' . $sequence,
        'diagnosticsOff' => '1',
        'stateCountsOff' => '1',
    ]);
};

$warmup = static function (int $port, string $workload, string $cellId) use ($url): void {
    // Runtime startup is outside the measurement. Retry briefly because a
    // freshly restarted FrankenPHP listener can accept TCP before its worker
    // is ready to answer the first PHP request.
    $deadline = microtime(true) + 12;
    do {
        $body = @file_get_contents($url($port, $workload, $cellId, 0), false, stream_context_create([
            'http' => ['timeout' => 2, 'ignore_errors' => true],
        ]));
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (is_array($decoded) && !isset($decoded['error'])) {
            return;
        }
        usleep(100000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Warmup did not return JSON for ' . $cellId);
};

/**
 * Closed-loop continuous load: a fixed number of client slots is kept busy
 * for the full measurement window and each completion immediately releases a
 * new request. There is no synchronization batch boundary.
 *
 * @return array<string,mixed>
 */
$continuousLoad = static function (
    int $port,
    string $workload,
    string $cellId,
    int $concurrency,
    float $duration,
    array $rootPids,
    callable $procStats,
) use ($root): array {
    // The load generator is split into independent Node.js lanes at higher
    // concurrency so one event-loop process does not become the measured
    // ceiling before the PHP worker. Lanes share a synchronized start time;
    // total client concurrency remains exact.
    $laneCount = min(4, $concurrency);
    $baseSlots = intdiv($concurrency, $laneCount);
    $extraSlots = $concurrency % $laneCount;
    $startAt = (int) floor(microtime(true) * 1000) + 350;
    $lanes = [];
    for ($lane = 0; $lane < $laneCount; $lane++) {
        $slots = $baseSlots + ($lane < $extraSlots ? 1 : 0);
        if ($slots < 1) {
            continue;
        }
        $command = [
            'node',
            $root . '/bin/runtime-shift-saturation-client.mjs',
            '--port=' . $port,
            '--workload=' . $workload,
            '--cell=' . $cellId . '-lane' . $lane,
            '--concurrency=' . $slots,
            '--duration=' . $duration,
            '--startAt=' . $startAt,
        ];
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start continuous-load client lane');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $lanes[] = ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => '', 'exitCode' => null];
    }

    $peakRss = 0;
    while (true) {
        $running = false;
        $openPipes = false;
        foreach ($lanes as $index => $lane) {
            foreach ([1, 2] as $pipeIndex) {
                $chunk = stream_get_contents($lane['pipes'][$pipeIndex]);
                if (is_string($chunk)) {
                    if ($pipeIndex === 1) {
                        $lanes[$index]['stdout'] .= $chunk;
                    } else {
                        $lanes[$index]['stderr'] .= $chunk;
                    }
                }
                if (!feof($lane['pipes'][$pipeIndex])) {
                    $openPipes = true;
                }
            }
            $status = proc_get_status($lane['process']);
            if ($status['running']) {
                $running = true;
            } elseif ($lanes[$index]['exitCode'] === null && array_key_exists('exitcode', $status)) {
                $lanes[$index]['exitCode'] = (int) $status['exitcode'];
            }
        }
        $stats = $procStats($rootPids);
        $peakRss = max($peakRss, (int) $stats['rssBytes']);
        if (!$running && !$openPipes) {
            break;
        }
        usleep(250000);
    }

    $results = [];
    $errors = [];
    foreach ($lanes as $index => $lane) {
        fclose($lane['pipes'][1]);
        fclose($lane['pipes'][2]);
        $closeCode = proc_close($lane['process']);
        $exitCode = $lane['exitCode'] ?? null;
        if ($exitCode === null || $exitCode === -1) {
            $exitCode = $closeCode;
        }
        if ($exitCode !== 0) {
            $errors[] = 'lane ' . $index . ' exit ' . $exitCode . ': ' . trim($lane['stderr']);
            continue;
        }
        $decoded = json_decode($lane['stdout'], true);
        if (!is_array($decoded)) {
            $errors[] =
                'lane '
                . $index
                . ' did not return JSON: '
                . trim($lane['stderr'])
                . ' / '
                . substr($lane['stdout'], 0, 200);
            continue;
        }
        $results[] = $decoded;
    }
    if ($errors !== []) {
        throw new RuntimeException('Continuous-load client failed: ' . implode('; ', $errors));
    }

    $latencies = [];
    $statusHistogram = [];
    $workerBoots = [];
    $workerPids = [];
    $applicationIds = [];
    $completed = 0;
    $successful = 0;
    $transportErrors = 0;
    $invalidJson = 0;
    $jsonSamples = 0;
    $applicationErrors = 0;
    $responseBytes = 0;
    $wallSeconds = 0.0;
    $clientCpuMilliseconds = 0.0;
    $maxLaneCpuUtilization = 0.0;
    $globalStartUnixMs = null;
    $globalEndUnixMs = null;
    $laneWallSeconds = [];
    foreach ($results as $result) {
        foreach ($result['latenciesMs'] as $latency) {
            $latencies[] = (float) $latency;
        }
        foreach ($result['statusHistogram'] as $status => $count) {
            $statusHistogram[$status] = ($statusHistogram[$status] ?? 0) + (int) $count;
        }
        foreach ($result['workerBootsInJsonSamples'] ?? [] as $value) {
            $workerBoots[(string) $value] = true;
        }
        foreach ($result['workerPidsInJsonSamples'] ?? [] as $value) {
            $workerPids[(string) $value] = true;
        }
        foreach ($result['applicationIdsInJsonSamples'] ?? [] as $value) {
            $applicationIds[(string) $value] = true;
        }
        $completed += (int) $result['completedRequests'];
        $successful += (int) $result['successfulRequests'];
        $transportErrors += (int) $result['transportErrors'];
        $invalidJson += (int) $result['invalidJsonResponses'];
        $jsonSamples += (int) $result['jsonSampledResponses'];
        $applicationErrors += (int) $result['applicationErrors'];
        $responseBytes += (int) $result['responseBytes'];
        $laneWallSeconds[] = round((float) $result['wallSeconds'], 4);
        $laneStart = (float) ($result['startedAtUnixMs'] ?? 0);
        $laneEnd = (float) ($result['endedAtUnixMs'] ?? 0);
        if ($laneStart > 0) {
            $globalStartUnixMs = $globalStartUnixMs === null ? $laneStart : min($globalStartUnixMs, $laneStart);
        }
        if ($laneEnd > 0) {
            $globalEndUnixMs = $globalEndUnixMs === null ? $laneEnd : max($globalEndUnixMs, $laneEnd);
        }
        $clientCpuMilliseconds += (float) $result['clientCpuMilliseconds'];
        $maxLaneCpuUtilization = max($maxLaneCpuUtilization, (float) $result['clientCpuUtilizationPercent']);
    }
    if ($globalStartUnixMs !== null && $globalEndUnixMs !== null && $globalEndUnixMs > $globalStartUnixMs) {
        $wallSeconds = ($globalEndUnixMs - $globalStartUnixMs) / 1000;
    } else {
        $wallSeconds = $laneWallSeconds === [] ? 0.0 : max($laneWallSeconds);
    }
    ksort($statusHistogram);

    return [
        'latenciesMs' => $latencies,
        'completedRequests' => $completed,
        'successfulRequests' => $successful,
        'transportErrors' => $transportErrors,
        'invalidJsonResponses' => $invalidJson,
        'jsonSampledResponses' => $jsonSamples,
        'applicationErrors' => $applicationErrors,
        'statusHistogram' => $statusHistogram,
        'responseBytes' => $responseBytes,
        'wallSeconds' => $wallSeconds,
        'clientCpuMilliseconds' => $clientCpuMilliseconds,
        'clientCpuUtilizationPercent' => $wallSeconds > 0
            ? round(($clientCpuMilliseconds / ($wallSeconds * 1000)) * 100, 2)
            : 0.0,
        'maxLaneCpuUtilizationPercent' => round($maxLaneCpuUtilization, 2),
        'clientLanes' => count($results),
        'laneWallSeconds' => $laneWallSeconds,
        'windowModel' => 'global window from the earliest observed lane start to the latest observed lane end',
        'throughputPerSecond' => $wallSeconds > 0 ? round($successful / $wallSeconds, 2) : 0.0,
        'peakObservedRssBytes' => $peakRss,
        'distinctWorkerBootsInJsonSamples' => count($workerBoots),
        'distinctWorkerPidsInJsonSamples' => count($workerPids),
        'distinctApplicationIdsInJsonSamples' => count($applicationIds),
    ];
};

foreach ($runtimes as $runtime) {
    $bound = @fsockopen('127.0.0.1', (int) $runtime['port'], $errno, $errstr, 0.2);
    if (is_resource($bound)) {
        fclose($bound);
        throw new RuntimeException(
            'Port ' . $runtime['port'] . ' is already bound; refusing to measure an orphaned runtime',
        );
    }
}

$fixtureDsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$fixtureUser = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$fixturePassword = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
$connectFixture = static function () use ($fixtureDsn, $fixtureUser, $fixturePassword): PDO {
    return PDO::connect($fixtureDsn, $fixtureUser, $fixturePassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
};
$fixturePdo = $connectFixture();
$fixtureSchema = getenv('RUNTIME_SHIFT_SCHEMA') ?: 'runtime_shift';
$resetFixtureData = static function () use ($fixturePdo, $fixtureSchema): void {
    // Rebuild the schema once for the suite, then reset only mutable fixture
    // rows between repetitions. Repeated DROP/CREATE noise would otherwise be
    // attributed to the measured workers.
    $fixturePdo->exec('SET search_path TO ' . $fixtureSchema);
    $fixturePdo->exec('TRUNCATE rs_orders, rs_order_lines RESTART IDENTITY CASCADE');
};
$fixtureStateCounts = static function () use ($connectFixture, $fixtureSchema): array {
    // Verify mutable state through a fresh connection outside the measured
    // worker. Counts are deliberately not part of the saturated W3 request.
    $pdo = $connectFixture();
    $pdo->exec('SET search_path TO ' . $fixtureSchema);
    return [
        'orders' => (int) $pdo->query('SELECT count(*) FROM rs_orders')->fetchColumn(),
        'orderLines' => (int) $pdo->query('SELECT count(*) FROM rs_order_lines')->fetchColumn(),
    ];
};

exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/runtime-shift-setup.php') . ' >/dev/null',
    $initialSetupOutput,
    $initialSetupCode,
);
if ($initialSetupCode !== 0) {
    throw new RuntimeException('Initial runtime schema setup failed');
}

$cells = [];
$runtimeOrder = array_keys($runtimes);
foreach ($workloads as $workload) {
    foreach ($concurrencies as $concurrency) {
        for ($repetition = 1; $repetition <= $repetitions; $repetition++) {
            // Interleave runtime families inside each repetition and reverse
            // the order on even repetitions. Machine load drifts over minutes;
            // adjacent pairs are much safer evidence than measuring one runtime
            // completely before the next.
            $orderedRuntimeIds = ($repetition % 2) === 0 ? array_reverse($runtimeOrder) : $runtimeOrder;
            foreach ($orderedRuntimeIds as $runtimeId) {
                $runtime = $runtimes[$runtimeId];
                $env = [
                    'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                    'HOME' => getenv('HOME') ?: '/tmp',
                    'RUNTIME_SHIFT_STRATEGY' => $runtime['strategy'],
                    'HEAVY_WORLD_DSN' => getenv('HEAVY_WORLD_DSN')
                        ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
                    'HEAVY_WORLD_USER' => getenv('HEAVY_WORLD_USER') ?: 'heavy',
                    'HEAVY_WORLD_PASSWORD' => getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
                    'RUNTIME_SHIFT_SCHEMA' => getenv('RUNTIME_SHIFT_SCHEMA') ?: 'runtime_shift',
                ];
                $started = $startProcess($runtime['command'], $env, $runtimeDir . '/' . $runtimeId . '.log');
                $rootPids = [$started['pid']];
                try {
                    $waitPort((int) $runtime['port']);
                    $cellId = $runtimeId . '-' . $workload . '-c' . $concurrency . '-rep' . $repetition;
                    $warmup((int) $runtime['port'], $workload, $cellId . '-warmup');
                    $resetFixtureData();
                    $beforeStats = $procStats($rootPids);
                    $beforeSystemCpu = $systemCpuTimes();
                    $load = $continuousLoad(
                        (int) $runtime['port'],
                        $workload,
                        $cellId,
                        $concurrency,
                        $durationSeconds,
                        $rootPids,
                        $procStats,
                    );
                    $afterStats = $procStats($rootPids);
                    $afterSystemCpu = $systemCpuTimes();
                    $fixtureAfter = $fixtureStateCounts();
                    $latencies = $load['latenciesMs'];
                    $cpuJiffies = max(0, (int) $afterStats['cpuJiffies'] - (int) $beforeStats['cpuJiffies']);
                    $cpuMilliseconds = $cpuJiffies * 10;
                    $successful = max(0, (int) $load['successfulRequests']);
                    $cells[] = [
                        'runtime' => $runtimeId,
                        'label' => $runtime['label'],
                        'family' => $runtime['family'],
                        'strategy' => $runtime['strategy'],
                        'workload' => $workload,
                        'clientConcurrency' => $concurrency,
                        'repetition' => $repetition,
                        'targetDurationSeconds' => $durationSeconds,
                        'wallSeconds' => round((float) $load['wallSeconds'], 4),
                        'completedRequests' => $load['completedRequests'],
                        'successfulRequests' => $successful,
                        'throughputPerSecond' => $load['throughputPerSecond'],
                        'latency' => [
                            'p50Ms' => round($percentile($latencies, 0.50), 4),
                            'p95Ms' => round($percentile($latencies, 0.95), 4),
                            'p99Ms' => round($percentile($latencies, 0.99), 4),
                            'maxMs' => $latencies === [] ? 0.0 : round(max($latencies), 4),
                            'samplesMs' => array_map(static fn(float $value): float => round($value, 3), $latencies),
                        ],
                        'errors' => [
                            'transport' => $load['transportErrors'],
                            'invalidJsonInSamples' => $load['invalidJsonResponses'],
                            'jsonSamples' => $load['jsonSampledResponses'],
                            'application' => $load['applicationErrors'],
                            'statusHistogram' => $load['statusHistogram'],
                        ],
                        'responseBytes' => $load['responseBytes'],
                        'fixtureVerification' => [
                            'ordersAfter' => $fixtureAfter['orders'],
                            'orderLinesAfter' => $fixtureAfter['orderLines'],
                            'expectedOrderRows' => $workload === 'w3' ? $successful : 0,
                            'matchesSuccessfulWrites' =>
                                $fixtureAfter['orders'] === ($workload === 'w3' ? $successful : 0)
                                    && $fixtureAfter['orderLines'] === ($workload === 'w3' ? $successful : 0),
                            'model' => 'fresh harness-side PostgreSQL connection after the measured window; W3 state counts are outside the measured request',
                        ],
                        'clientLoadGenerator' => [
                            'cpuMilliseconds' => round((float) $load['clientCpuMilliseconds'], 3),
                            'cpuUtilizationPercent' => $load['clientCpuUtilizationPercent'],
                            'lanes' => $load['clientLanes'],
                            'maxLaneCpuUtilizationPercent' => $load['maxLaneCpuUtilizationPercent'],
                            'laneWallSeconds' => $load['laneWallSeconds'],
                            'windowModel' => $load['windowModel'],
                            'nearSingleCoreSaturation' => (float) $load['maxLaneCpuUtilizationPercent'] >= 85.0,
                        ],
                        'processResources' => [
                            'rssBeforeBytes' => $beforeStats['rssBytes'],
                            'rssAfterBytes' => $afterStats['rssBytes'],
                            'rssGrowthBytes' => (int) $afterStats['rssBytes'] - (int) $beforeStats['rssBytes'],
                            'peakObservedRssBytes' => max(
                                (int) $load['peakObservedRssBytes'],
                                (int) $beforeStats['rssBytes'],
                                (int) $afterStats['rssBytes'],
                            ),
                            'cpuJiffiesObserved' => $cpuJiffies,
                            'cpuMillisecondsObserved' => $cpuMilliseconds,
                            'cpuMillisecondsPerSuccessfulRequestObserved' => $successful > 0
                                ? round($cpuMilliseconds / $successful, 4)
                                : null,
                            'systemCpuBusyPercent' => ((int) $afterSystemCpu['total'] - (int) $beforeSystemCpu['total'])
                            > 0
                                ? round(
                                    (
                                        ((int) $afterSystemCpu['busy'] - (int) $beforeSystemCpu['busy'])
                                        / ((int) $afterSystemCpu['total'] - (int) $beforeSystemCpu['total'])
                                    ) * 100,
                                    2,
                                )
                                : null,
                            'model' => 'coarse process-tree sampling; short-lived descendants can exit before their final CPU/RSS is observed, especially RoadRunner max_jobs=1',
                        ],
                        'workerIdentity' => [
                            'distinctWorkerBootsInJsonSamples' => $load['distinctWorkerBootsInJsonSamples'],
                            'distinctWorkerPidsInJsonSamples' => $load['distinctWorkerPidsInJsonSamples'],
                            'distinctApplicationIdsInJsonSamples' => $load['distinctApplicationIdsInJsonSamples'],
                        ],
                    ];
                    echo 'done ', $cellId, "\n";
                } finally {
                    $stopProcess($started);
                }
            }
        }
    }
}

$grouped = [];
foreach ($cells as $cell) {
    $strategyKey = $cell['strategy'] === 's1' ? 'rebuilt' : 'persistent';
    $key = implode('/', [$cell['family'], $cell['workload'], $strategyKey, $cell['clientConcurrency']]);
    $grouped[$key][] = $cell;
}
$medians = [];
foreach ($grouped as $key => $group) {
    $throughputs = array_map(static fn(array $cell): float => (float) $cell['throughputPerSecond'], $group);
    $p95s = array_map(static fn(array $cell): float => (float) $cell['latency']['p95Ms'], $group);
    $first = $group[0];
    $medians[$key] = [
        'family' => $first['family'],
        'workload' => $first['workload'],
        'strategy' => $first['strategy'],
        'runtime' => $first['runtime'],
        'clientConcurrency' => $first['clientConcurrency'],
        'repetitions' => count($group),
        'throughputPerSecondMedian' => round($medianValues($throughputs), 2),
        'p95MsMedian' => round($medianValues($p95s), 4),
        'throughputPerSecondValues' => array_map(static fn(float $value): float => round($value, 2), $throughputs),
        'p95MsValues' => array_map(static fn(float $value): float => round($value, 4), $p95s),
    ];
}
$comparisons = [];
foreach ($medians as $rebuilt) {
    if ($rebuilt['strategy'] !== 's1') {
        continue;
    }
    foreach ($medians as $persistent) {
        if (
            $persistent['strategy'] !== 's3'
            || $persistent['family'] !== $rebuilt['family']
            || $persistent['workload'] !== $rebuilt['workload']
            || $persistent['clientConcurrency'] !== $rebuilt['clientConcurrency']
        ) {
            continue;
        }
        $ratio = $rebuilt['throughputPerSecondMedian'] > 0
            ? $persistent['throughputPerSecondMedian'] / $rebuilt['throughputPerSecondMedian']
            : null;
        $comparisons[] = [
            'familyWorkload' => $rebuilt['family'] . '/' . $rebuilt['workload'],
            'clientConcurrency' => $rebuilt['clientConcurrency'],
            'repetitions' => min($rebuilt['repetitions'], $persistent['repetitions']),
            'rebuiltRuntime' => $rebuilt['runtime'],
            'persistentRuntime' => $persistent['runtime'],
            'rebuiltThroughputPerSecondMedian' => $rebuilt['throughputPerSecondMedian'],
            'persistentThroughputPerSecondMedian' => $persistent['throughputPerSecondMedian'],
            'persistentToRebuiltThroughputRatio' => $ratio === null ? null : round($ratio, 3),
            'rebuiltThroughputValues' => $rebuilt['throughputPerSecondValues'],
            'persistentThroughputValues' => $persistent['throughputPerSecondValues'],
            'rebuiltP95MsMedian' => $rebuilt['p95MsMedian'],
            'persistentP95MsMedian' => $persistent['p95MsMedian'],
            'rebuiltP95Values' => $rebuilt['p95MsValues'],
            'persistentP95Values' => $persistent['p95MsValues'],
        ];
    }
}

$postgresVersion = 'unavailable';
try {
    $postgresVersion = (string) PDO::connect(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    )
        ->query('SHOW server_version')
        ->fetchColumn();
} catch (Throwable) {
}

$artifact = [
    'suite' => 'runtime-shift-saturation',
    'generatedAt' => gmdate('c'),
    'measurementModel' => 'continuous closed-loop local HTTP load with unmeasured warmup requests per cell and reduced diagnostic response envelopes for a fixed duration at increasing client concurrency; saturation W3 measures the transactional write while table cardinality is verified through a fresh harness-side connection after the cell rather than counted inside every measured request; one PHP worker per runtime; runtime order is interleaved and reversed across repetitions to reduce time-order bias; throughput uses the global lane window and includes the drain tail after new issue stops; compare lifecycle cells only within the same runtime family, never as a server ranking',
    'environment' => [
        'phpCliHarness' => PHP_VERSION,
        'node' => trim((string) shell_exec('node --version 2>/dev/null')),
        'frankenphp' => trim((string) shell_exec(escapeshellarg($franken) . ' version 2>/dev/null')),
        'roadrunner' => trim((string) shell_exec(escapeshellarg($rr) . ' --version 2>/dev/null')),
        'postgres' => $postgresVersion,
        'workersPerRuntime' => 1,
        'client' => 'one to four synchronized Node.js lane processes using core http keep-alive slots on loopback',
        'cpuThreads' => (int) trim((string) shell_exec('nproc 2>/dev/null')),
        'loadGeneration' => 'closed loop; client CPU can become a ceiling at high persistent throughput and is part of the validity limits; response JSON is decoded only for the first 20 non-empty responses and every 16th thereafter in each lane',
    ],
    'parameters' => [
        'durationSeconds' => $durationSeconds,
        'concurrencies' => $concurrencies,
        'workloads' => $workloads,
        'repetitions' => $repetitions,
        'fixtureReset' => 'one schema build per suite; mutable order rows are truncated after warmup and before each measured cell',
        'diagnosticsOff' => true,
        'stateCountsOff' => true,
        'workloadLabels' => [
            'w0' => 'minimal HTTP response without PostgreSQL access',
            'w2' => 'PostgreSQL read of five products',
            'w3' => 'transactional PostgreSQL order write; cardinality counts are verified externally after the cell',
        ],
    ],
    'cells' => $cells,
    'withinFamilyComparisons' => $comparisons,
];
if (!is_dir(dirname($out)) && !mkdir(dirname($out), 0777, true)) {
    throw new RuntimeException('Cannot create artifact directory');
}
$encoded = json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
// Keep large numeric latency samples raw but on one line. Pretty-printing each
// sample on its own line would multiply the artifact size without adding evidence.
$lines = explode("\n", $encoded);
$compacted = [];
$inSamples = false;
$samplePrefix = '';
$sampleValues = [];
foreach ($lines as $line) {
    if (!$inSamples && str_contains($line, '"samplesMs": [')) {
        $inSamples = true;
        $samplePrefix = $line;
        $sampleValues = [];
        continue;
    }
    if ($inSamples) {
        $trimmed = trim($line);
        if ($trimmed === ']' || $trimmed === '],') {
            $compacted[] = $samplePrefix . ' ' . implode(', ', $sampleValues) . ($trimmed === '],' ? '],' : ']');
            $inSamples = false;
        } else {
            $sampleValues[] = rtrim($trimmed, ',');
        }
        continue;
    }
    $compacted[] = $line;
}
$encoded = implode("\n", $compacted);
file_put_contents($out, $encoded . "\n");
echo 'wrote ', $out, "\n";
