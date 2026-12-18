<?php

declare(strict_types=1);

/**
 * Runtime lifecycle matrix (V1/V4/V6): launches real local HTTP runtimes,
 * executes the common synthetic workload sequence, and records structural
 * counters, latency dispersion, memory and process-tree CPU. No arbitrary
 * timing threshold is enforced here; assertion gates validate lifecycle shape.
 *
 * Usage: php bin/runtime-shift-matrix.php [--runtimes=r1,r2,r3,r4,r5,r6,r7,r8] [--requests=36] [--out=path]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$options = getopt('', ['runtimes::', 'requests::', 'workloads::', 'out::', 'omit-responses']);
$runtimeIds = array_map('trim', explode(',', (string) ($options['runtimes'] ?? 'r1,r2,r3,r4,r5,r6,r7,r8')));
$requestCount = (int) ($options['requests'] ?? 36);
$workloads = array_map('trim', explode(',', (string) ($options['workloads'] ?? 'w0,w1,w2,w3,w4,w5')));
$out = (string) ($options['out'] ?? $root . '/benchmarks/results/runtime-shift-matrix.json');
$runtimeDir = $root . '/runtime/runtime-shift';
if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0777, true)) {
    throw new RuntimeException('Cannot create runtime directory');
}

$writeFile = static function (string $path, string $contents): void {
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
};

$phpFpmConfig = static function () use ($root, $runtimeDir): string {
    return <<<CONF
[global]
pid = {$runtimeDir}/php-fpm.pid
error_log = {$runtimeDir}/php-fpm-error.log
daemonize = no

[www]
user = ubuntu
group = ubuntu
listen = 127.0.0.1:19101
pm = static
pm.max_children = 1
pm.max_requests = 0
clear_env = no
catch_workers_output = yes
php_admin_value[opcache.enable] = 1
php_admin_value[opcache.enable_cli] = 0
php_admin_value[opcache.jit] = disable
php_admin_value[zend.assertions] = -1
env[RUNTIME_SHIFT_STRATEGY] = s3
env[HEAVY_WORLD_DSN] = "pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test"
env[HEAVY_WORLD_USER] = "heavy"
env[HEAVY_WORLD_PASSWORD] = "heavy"
CONF;
};

$nginxConfig = static function () use ($root, $runtimeDir): string {
    $appRoot = $root . '/experiments/runtime-shift/application';
    return <<<CONF
pid {$runtimeDir}/nginx.pid;
error_log {$runtimeDir}/nginx-error.log warn;
worker_processes 1;
daemon off;
events { worker_connections 128; }
http {
    access_log off;
    include /etc/nginx/mime.types;
    default_type application/octet-stream;
    server {
        listen 127.0.0.1:19001;
        root {$appRoot};
        location / {
            fastcgi_pass 127.0.0.1:19101;
            include /etc/nginx/fastcgi_params;
            fastcgi_param SCRIPT_FILENAME {$appRoot}/index.php;
        }
    }
}
CONF;
};

$caddyWorkerConfig = static function (int $port) use ($root): string {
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
    reset_timeout: 10s
    destroy_timeout: 10s
logs:
  level: error
  mode: production
YAML;
};

$writeFile($runtimeDir . '/php-fpm.conf', $phpFpmConfig());
$writeFile($runtimeDir . '/nginx.conf', $nginxConfig());
$writeFile($runtimeDir . '/rr-rebuilt.yaml', $rrConfig(19005, 1));
$writeFile($runtimeDir . '/rr-persistent.yaml', $rrConfig(19006, 0));
$writeFile($runtimeDir . '/Caddyfile-r3', $caddyWorkerConfig(19003));
$writeFile($runtimeDir . '/Caddyfile-r4', $caddyWorkerConfig(19004));
$writeFile($runtimeDir . '/Caddyfile-r7', $caddyWorkerConfig(19007));
$writeFile($runtimeDir . '/Caddyfile-r8', $caddyWorkerConfig(19008));
$frankenClassicIniDir = $runtimeDir . '/franken-classic-ini';
if (!is_dir($frankenClassicIniDir) && !mkdir($frankenClassicIniDir, 0777, true)) {
    throw new RuntimeException('Cannot create FrankenPHP classic ini directory');
}
$writeFile($frankenClassicIniDir . '/99-runtime-shift.ini', "zend.assertions=-1\nopcache.enable=1\nopcache.jit=disable\n");

$franken = $root . '/runtime/bin/frankenphp-1.9.1-gnu';
$rr = $root . '/runtime/bin/rr';
if (!is_executable($franken)) {
    throw new RuntimeException('Missing runtime/bin/frankenphp-1.9.1-gnu; run bin/runtime-shift-download-runtimes.php');
}
if (!is_executable($rr)) {
    throw new RuntimeException('Missing runtime/bin/rr; run bin/runtime-shift-download-runtimes.php');
}

$runtimes = [
    'r1' => [
        'label' => 'PHP-FPM behind nginx',
        'lifecycle' => 'rebuilt PHP request state in a persistent FPM worker',
        'port' => 19001,
        'strategy' => 's3',
        'path' => '/',
        'commands' => [
            ['php-fpm8.4', '--nodaemonize', '--fpm-config', $runtimeDir . '/php-fpm.conf'],
            ['nginx', '-c', $runtimeDir . '/nginx.conf'],
        ],
    ],
    'r2' => [
        'label' => 'FrankenPHP classic',
        'lifecycle' => 'rebuilt PHP request state',
        'port' => 19002,
        'strategy' => 's3',
        'path' => '/index.php',
        'commands' => [
            [$franken, 'php-server', '--root', $root . '/experiments/runtime-shift/application', '--listen', '127.0.0.1:19002', '--no-compress'],
        ],
        'extraEnv' => ['PHP_INI_SCAN_DIR' => $frankenClassicIniDir],
    ],
    'r3' => [
        'label' => 'FrankenPHP worker, application rebuilt per request',
        'lifecycle' => 'persistent PHP worker process, reconstructed application',
        'port' => 19003,
        'strategy' => 's1',
        'path' => '/',
        'commands' => [
            [$franken, 'run', '--adapter', 'caddyfile', '--config', $runtimeDir . '/Caddyfile-r3'],
        ],
    ],
    'r4' => [
        'label' => 'FrankenPHP worker, persistent application with reset',
        'lifecycle' => 'persistent PHP worker process and application',
        'port' => 19004,
        'strategy' => 's3',
        'path' => '/',
        'commands' => [
            [$franken, 'run', '--adapter', 'caddyfile', '--config', $runtimeDir . '/Caddyfile-r4'],
        ],
    ],
    'r5' => [
        'label' => 'RoadRunner max_jobs=1',
        'lifecycle' => 'worker process reconstructed after every request',
        'port' => 19005,
        'strategy' => 's1',
        'path' => '/',
        'commands' => [
            [$rr, 'serve', '-c', $runtimeDir . '/rr-rebuilt.yaml'],
        ],
    ],
    'r6' => [
        'label' => 'RoadRunner persistent worker',
        'lifecycle' => 'persistent PHP worker process and application',
        'port' => 19006,
        'strategy' => 's3',
        'path' => '/',
        'commands' => [
            [$rr, 'serve', '-c', $runtimeDir . '/rr-persistent.yaml'],
        ],
    ],
    'r7' => [
        'label' => 'FrankenPHP worker, rebuilt application with reused connection',
        'lifecycle' => 'persistent PHP worker process, reconstructed application, worker-lifetime PostgreSQL connection',
        'port' => 19007,
        'strategy' => 's5',
        'path' => '/',
        'commands' => [
            [$franken, 'run', '--adapter', 'caddyfile', '--config', $runtimeDir . '/Caddyfile-r7'],
        ],
    ],
    'r8' => [
        'label' => 'FrankenPHP worker, persistent application with rebuilt connection',
        'lifecycle' => 'persistent PHP worker process and application, PostgreSQL connection rotated per request',
        'port' => 19008,
        'strategy' => 's6',
        'path' => '/',
        'commands' => [
            [$franken, 'run', '--adapter', 'caddyfile', '--config', $runtimeDir . '/Caddyfile-r8'],
        ],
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
    if (is_resource($started['process'])) {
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
    }
};

$waitPort = static function (int $port, float $timeoutSeconds = 10.0): float {
    $started = microtime(true);
    $deadline = $started + $timeoutSeconds;
    while (microtime(true) < $deadline) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($socket)) {
            fclose($socket);
            return (microtime(true) - $started) * 1000;
        }
        usleep(50000);
    }
    throw new RuntimeException('Port ' . $port . ' did not accept connections');
};

$httpGet = static function (int $port, string $path, array $query): array {
    $url = 'http://127.0.0.1:' . $port . $path . '?' . http_build_query($query);
    $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 10, 'ignore_errors' => true]]);
    $body = false;
    $deadline = microtime(true) + 3.0;
    do {
        $attemptStarted = hrtime(true);
        $body = @file_get_contents($url, false, $context);
        if (is_string($body) && json_decode($body, true) !== null) {
            $latencyMs = ((float) hrtime(true) - $attemptStarted) / 1e6;
            break;
        }
        $body = false;
        usleep(50000);
    } while (microtime(true) < $deadline);
    if (!is_string($body)) {
        throw new RuntimeException('HTTP request failed: ' . $url);
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Invalid JSON response: ' . substr($body, 0, 300));
    }
    return ['latencyMs' => $latencyMs, 'body' => $decoded];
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

$cells = [];
foreach ($runtimeIds as $runtimeId) {
    if (!isset($runtimes[$runtimeId])) {
        throw new RuntimeException('Unknown runtime ' . $runtimeId);
    }
    $runtime = $runtimes[$runtimeId];
    $alreadyBound = @fsockopen('127.0.0.1', (int) $runtime['port'], $errno, $errstr, 0.2);
    if (is_resource($alreadyBound)) {
        fclose($alreadyBound);
        throw new RuntimeException('Port ' . $runtime['port'] . ' is already bound; refusing to measure an orphaned runtime');
    }
    // Synthetic database state is reset per runtime cell so W3/W5 outcomes are comparable.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/runtime-shift-setup.php') . ' >/dev/null', $setupOutput, $setupCode);
    if ($setupCode !== 0) {
        throw new RuntimeException('Runtime schema setup failed');
    }

    $env = [
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
        'RUNTIME_SHIFT_STRATEGY' => $runtime['strategy'],
        'HEAVY_WORLD_DSN' => getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        'HEAVY_WORLD_USER' => getenv('HEAVY_WORLD_USER') ?: 'heavy',
        'HEAVY_WORLD_PASSWORD' => getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        'RUNTIME_SHIFT_SCHEMA' => getenv('RUNTIME_SHIFT_SCHEMA') ?: 'runtime_shift',
    ] + (is_array($runtime['extraEnv'] ?? null) ? $runtime['extraEnv'] : []);
    $startedProcesses = [];
    foreach ($runtime['commands'] as $i => $command) {
        $startedProcesses[] = $startProcess($command, $env, $runtimeDir . '/' . $runtimeId . '-' . $i . '.log');
    }
    try {
        $runtimeStart = microtime(true);
        $waitPort((int) $runtime['port']);
        $rootPids = array_map(static fn(array $p): int => $p['pid'], $startedProcesses);
        $preWarmStats = $procStats($rootPids);
        // Runtime warmup is intentionally outside the measured cells. Some
        // servers accept TCP before their PHP threads are ready; treating that
        // transport initialization as application latency would confound the
        // lifecycle comparison. Cold/container-hot distinctions are measured
        // separately by the amortization harness.
        $httpGet((int) $runtime['port'], (string) $runtime['path'], [
            'workload' => 'w0',
            'user' => 'warmup',
            'org' => 'none',
            'sequence' => 'warmup',
            'requestId' => $runtimeId . '-warmup',
        ]);
        $startupMs = (microtime(true) - $runtimeStart) * 1000;
        $beforeStats = $procStats($rootPids);
        $responses = [];
        $peakRss = (int) $beforeStats['rssBytes'];
        $warmupRss = null;
        $measurementStarted = microtime(true);
        $instrumentationMs = 0.0;
        $sampleEvery = max(1, intdiv($requestCount, 100));
        for ($i = 0; $i < $requestCount; $i++) {
            $workload = $workloads[$i % count($workloads)];
            $query = [
                'workload' => $workload,
                'user' => 'user-a',
                'org' => 'org-a',
                'sequence' => (string) $i,
                'requestId' => $runtimeId . '-' . $i,
            ];
            $result = $httpGet((int) $runtime['port'], (string) $runtime['path'], $query);
            if ($i === 0 || $i === $requestCount - 1 || $i % $sampleEvery === 0) {
                $sampleStarted = microtime(true);
                $stats = $procStats($rootPids);
                $instrumentationMs += (microtime(true) - $sampleStarted) * 1000;
                $peakRss = max($peakRss, (int) $stats['rssBytes']);
                if ($i === 0) {
                    $warmupRss = (int) $stats['rssBytes'];
                }
            }
            $body = $result['body'];
            unset($body['metricsCumulative']);
            if (array_key_exists('omit-responses', $options)) {
                $body = array_intersect_key($body, array_flip(['error', 'worker', 'metricsDelta', 'applicationBoot']));
            }
            $responses[] = [
                'index' => $i,
                'workload' => $workload,
                'latencyMs' => round((float) $result['latencyMs'], 4),
                'body' => $body,
            ];
        }
        $measuredWallMs = ((microtime(true) - $measurementStarted) * 1000) - $instrumentationMs;
        $afterStats = $procStats($rootPids);
    } finally {
        foreach (array_reverse($startedProcesses) as $started) {
            $stopProcess($started);
        }
    }

    $latencies = array_map(static fn(array $r): float => (float) $r['latencyMs'], $responses);
    $steadyLatencies = array_slice($latencies, 1);
    $workerPids = array_values(array_unique(array_map(static fn(array $r): int => (int) ($r['body']['worker']['pid'] ?? 0), $responses)));
    $workerBootIds = array_values(array_unique(array_map(static fn(array $r): string => (string) ($r['body']['worker']['bootId'] ?? ''), $responses)));
    $applicationIds = array_values(array_unique(array_map(static fn(array $r): int => (int) ($r['body']['worker']['applicationId'] ?? 0), $responses)));
    $workerTransitions = [];
    $previousWorkerKey = null;
    foreach ($responses as $response) {
        $worker = $response['body']['worker'] ?? [];
        // Application identity is intentionally excluded: R3 rebuilds the
        // application inside one worker boot, while a worker/script restart is
        // identified by process id plus the kernel boot identifier.
        $workerKey = implode('/', [(string) ($worker['pid'] ?? ''), (string) ($worker['bootId'] ?? '')]);
        if ($previousWorkerKey !== null && $workerKey !== $previousWorkerKey) {
            $workerTransitions[] = ['index' => $response['index'], 'worker' => $worker];
        }
        $previousWorkerKey = $workerKey;
    }
    $structural = [];
    $perWorkload = [];
    foreach ($responses as $response) {
        foreach (['metricsDelta' => '', 'applicationBoot' => 'boot'] as $deltaKey => $prefix) {
            $delta = $response['body'][$deltaKey] ?? [];
            foreach ($delta as $key => $value) {
                $structuralKey = ($prefix === '' ? '' : $prefix . '.') . $key;
                if (is_int($value)) {
                    $structural[$structuralKey] = ($structural[$structuralKey] ?? 0) + $value;
                } elseif (is_array($value)) {
                    foreach ($value as $nestedKey => $nestedValue) {
                        if (is_int($nestedValue) || is_float($nestedValue)) {
                            $nestedStructuralKey = $structuralKey . '.' . $nestedKey;
                            $structural[$nestedStructuralKey] = ($structural[$nestedStructuralKey] ?? 0) + $nestedValue;
                        }
                    }
                }
            }
        }
        $workload = $response['workload'];
        $perWorkload[$workload]['latenciesMs'][] = $response['latencyMs'];
    }
    foreach ($perWorkload as $workload => &$workloadData) {
        $values = $workloadData['latenciesMs'];
        $workloadData = [
            'count' => count($values),
            'p50Ms' => round($percentile($values, 0.50), 4),
            'p95Ms' => round($percentile($values, 0.95), 4),
            'p99Ms' => round($percentile($values, 0.99), 4),
        ];
    }
    unset($workloadData);
    foreach ($structural as $key => $value) {
        if (is_float($value)) {
            $structural[$key] = round($value, 4);
        }
    }
    $applicationErrorCount = count(array_filter($responses, static fn(array $response): bool => isset($response['body']['error'])));

    $cells[] = [
        'runtime' => $runtimeId,
        'label' => $runtime['label'],
        'lifecycle' => $runtime['lifecycle'],
        'strategy' => $runtime['strategy'],
        'startupPortWaitMs' => round($startupMs, 3),
        'requestCount' => $requestCount,
        'firstRequestMs' => round($latencies[0] ?? 0.0, 4),
        'steadyState' => [
            'p50Ms' => round($percentile($steadyLatencies, 0.50), 4),
            'p95Ms' => round($percentile($steadyLatencies, 0.95), 4),
            'p99Ms' => round($percentile($steadyLatencies, 0.99), 4),
        ],
        'allRequests' => [
            'p50Ms' => round($percentile($latencies, 0.50), 4),
            'p95Ms' => round($percentile($latencies, 0.95), 4),
            'p99Ms' => round($percentile($latencies, 0.99), 4),
        ],
        'throughputPerSecond' => $measuredWallMs > 0 ? round($requestCount / ($measuredWallMs / 1000), 2) : 0.0,
        'measuredWallMs' => round($measuredWallMs, 3),
        'processMemory' => [
            'sampleEveryRequests' => $sampleEvery,
            'preWarmupRssBytes' => $preWarmStats['rssBytes'],
            'startRssBytes' => $beforeStats['rssBytes'],
            'afterFirstRequestRssBytes' => $warmupRss,
            'endRssBytes' => $afterStats['rssBytes'],
            'peakObservedRssBytes' => $peakRss,
            'initialLoadingGrowthBytes' => max(0, (int) ($warmupRss ?? 0) - (int) $beforeStats['rssBytes']),
            'growthAfterWarmupBytes' => max(0, (int) $afterStats['rssBytes'] - (int) ($warmupRss ?? $beforeStats['rssBytes'])),
        ],
        'processCpuJiffies' => (int) $afterStats['cpuJiffies'] - (int) $beforeStats['cpuJiffies'],
        'workerPids' => $workerPids,
        'workerBootIds' => $workerBootIds,
        'workerRestartCount' => count($workerTransitions),
        'workerTransitions' => $workerTransitions,
        'applicationIds' => $applicationIds,
        'structuralSums' => $structural,
        'perWorkload' => $perWorkload,
        'applicationErrorCount' => $applicationErrorCount,
        'responses' => array_key_exists('omit-responses', $options) ? 'omitted for artifact size' : $responses,
    ];
    echo 'done ', $runtimeId, "\n";
}

$postgresVersion = '';
try {
    $postgresVersion = (string) PDO::connect(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    )->query('SHOW server_version')->fetchColumn();
} catch (Throwable) {
    $postgresVersion = 'unavailable';
}

$artifact = [
    'suite' => 'runtime-shift-matrix',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'phpCliHarness' => PHP_VERSION,
        'phpFpm' => trim((string) shell_exec('php-fpm8.4 -v 2>/dev/null | head -1')),
        'phpCliRoadRunner' => trim((string) shell_exec('php8.4 -v 2>/dev/null | head -1')),
        'frankenphp' => trim((string) shell_exec(escapeshellarg($franken) . ' version 2>/dev/null')),
        'roadrunner' => trim((string) shell_exec(escapeshellarg($rr) . ' --version 2>/dev/null')),
        'postgres' => $postgresVersion,
        'composer' => [
            'lekoala/kaly-db' => Composer\InstalledVersions::getVersion('lekoala/kaly-db'),
            'spiral/roadrunner-http' => Composer\InstalledVersions::getVersion('spiral/roadrunner-http'),
            'nyholm/psr7' => Composer\InstalledVersions::getVersion('nyholm/psr7'),
        ],
        'opcache' => 'enabled for PHP-FPM and FrankenPHP server runtimes; RoadRunner workers run php8.4 with opcache.enable_cli=1; JIT disabled where configurable',
        'jit' => 'disabled for the main matrix',
        'assertions' => 'production mode for measured runtimes where configurable',
        'workers' => 1,
        'cpuThreads' => (int) trim((string) shell_exec('nproc 2>/dev/null')),
    ],
    'measurementModel' => 'one unmeasured runtime-readiness request, then sequential local HTTP requests, one worker, no concurrency; process-tree RSS sampled at most once per request and at most about 100 samples per series; CPU is the coarse proc-stat jiffies delta',
    'workloads' => $workloads,
    'cells' => $cells,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo 'wrote ', $out, "\n";
