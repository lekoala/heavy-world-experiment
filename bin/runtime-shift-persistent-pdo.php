<?php

declare(strict_types=1);

/**
 * PHP-FPM persistent-PDO probe. Unlike the worker resource matrix, the PHP
 * application object graph is necessarily request-scoped here; only the PDO
 * persistent-connection cache can survive inside one FPM worker process.
 */

$root = dirname(__DIR__);
$out = $argv[1] ?? $root . '/benchmarks/results/runtime-shift-persistent-pdo.json';
$runtimeDir = $root . '/runtime/runtime-shift';
if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0777, true)) {
    throw new RuntimeException('Cannot create runtime directory');
}

$writeFile = static function (string $path, string $contents): void {
    file_put_contents($path, $contents);
};

$fpmConfig = static function (string $name, int $port, bool $persistent, string $strategy = 's3') use ($runtimeDir): string {
    $persistentValue = $persistent ? '1' : '0';
    return <<<CONF
[global]
pid = {$runtimeDir}/{$name}-php-fpm.pid
error_log = {$runtimeDir}/{$name}-php-fpm-error.log
daemonize = no

[www]
user = ubuntu
group = ubuntu
listen = 127.0.0.1:{$port}
pm = static
pm.max_children = 1
pm.max_requests = 0
clear_env = no
catch_workers_output = yes
php_admin_value[opcache.enable] = 1
php_admin_value[opcache.enable_cli] = 0
php_admin_value[opcache.jit] = disable
php_admin_value[zend.assertions] = -1
env[RUNTIME_SHIFT_STRATEGY] = {$strategy}
env[RUNTIME_SHIFT_PERSISTENT_PDO] = {$persistentValue}
env[HEAVY_WORLD_DSN] = "pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test"
env[HEAVY_WORLD_USER] = "heavy"
env[HEAVY_WORLD_PASSWORD] = "heavy"
CONF;
};

$nginxConfig = static function (string $name, int $httpPort, int $fastcgiPort) use ($root, $runtimeDir): string {
    $appRoot = $root . '/experiments/runtime-shift/application';
    return <<<CONF
pid {$runtimeDir}/{$name}-nginx.pid;
error_log {$runtimeDir}/{$name}-nginx-error.log warn;
worker_processes 1;
daemon off;
events { worker_connections 128; }
http {
    access_log off;
    include /etc/nginx/mime.types;
    default_type application/octet-stream;
    server {
        listen 127.0.0.1:{$httpPort};
        root {$appRoot};
        location / {
            fastcgi_pass 127.0.0.1:{$fastcgiPort};
            include /etc/nginx/fastcgi_params;
            fastcgi_param SCRIPT_FILENAME {$appRoot}/index.php;
        }
    }
}
CONF;
};

$writeFile($runtimeDir . '/php-fpm-pdo-normal.conf', $fpmConfig('pdo-normal', 19501, false));
$writeFile($runtimeDir . '/nginx-pdo-normal.conf', $nginxConfig('pdo-normal', 19401, 19501));
$writeFile($runtimeDir . '/php-fpm-pdo-persistent.conf', $fpmConfig('pdo-persistent', 19502, true));
$writeFile($runtimeDir . '/nginx-pdo-persistent.conf', $nginxConfig('pdo-persistent', 19402, 19502));
$writeFile($runtimeDir . '/php-fpm-pdo-hazard.conf', $fpmConfig('pdo-hazard', 19503, true, 's2'));
$writeFile($runtimeDir . '/nginx-pdo-hazard.conf', $nginxConfig('pdo-hazard', 19403, 19503));

$startProcess = static function (array $command, string $logPath) use ($root) {
    $stdout = fopen($logPath, 'ab');
    if ($stdout === false) {
        throw new RuntimeException('Cannot open probe log');
    }
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $stdout, 2 => $stdout], $pipes, $root, [
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
    ]);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start ' . implode(' ', $command));
    }
    return $process;
};

$stopProcess = static function (mixed $process): void {
    if (!is_resource($process)) {
        return;
    }
    proc_terminate($process, SIGTERM);
    $deadline = microtime(true) + 3;
    while (microtime(true) < $deadline) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            break;
        }
        usleep(50000);
    }
    $status = proc_get_status($process);
    if ($status['running']) {
        proc_terminate($process, SIGKILL);
    }
    proc_close($process);
};

$httpGet = static function (int $port, array $query): array {
    $url = 'http://127.0.0.1:' . $port . '/?' . http_build_query($query);
    $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 2, 'ignore_errors' => true]]);
    $started = microtime(true);
    $body = @file_get_contents($url, false, $context);
    if (!is_string($body)) {
        throw new RuntimeException('HTTP request failed: ' . $url);
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Invalid JSON response: ' . substr($body, 0, 200));
    }
    return ['latencyMs' => (microtime(true) - $started) * 1000, 'body' => $decoded];
};

$waitHealthy = static function (int $port) use ($httpGet): void {
    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        try {
            $response = $httpGet($port, ['workload' => 'w0', 'user' => 'warmup', 'org' => 'none', 'requestId' => 'pdo-warmup']);
            if (!isset($response['body']['error'])) {
                return;
            }
        } catch (Throwable) {
        }
        usleep(100000);
    }
    throw new RuntimeException('PHP-FPM probe did not become healthy on port ' . $port);
};

$median = static function (array $values): float {
    sort($values);
    return $values === [] ? 0.0 : (float) $values[intdiv(count($values), 2)];
};

$runCell = static function (string $name, int $httpPort, string $fpmConfigPath, string $nginxConfigPath) use ($runtimeDir, $startProcess, $stopProcess, $httpGet, $waitHealthy, $median): array {
    foreach ([$httpPort] as $port) {
        $bound = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($bound)) {
            fclose($bound);
            throw new RuntimeException('Persistent PDO probe port ' . $port . ' is already bound');
        }
    }
    $fpm = $startProcess(['php-fpm8.4', '--nodaemonize', '--fpm-config', $fpmConfigPath], $runtimeDir . '/' . $name . '-fpm.log');
    $nginx = null;
    try {
        $nginx = $startProcess(['nginx', '-c', $nginxConfigPath], $runtimeDir . '/' . $name . '-nginx.log');
        $waitHealthy($httpPort);
        // Warm the PHP class/function path without measuring it. For the
        // persistent cell this also establishes the first cached connection;
        // the probe therefore compares steady request behavior, not first-connect cost.
        $httpGet($httpPort, ['workload' => 'w6', 'user' => 'warmup', 'org' => 'none', 'requestId' => $name . '-pdo-warmup']);

        $samples = [];
        for ($i = 0; $i < 12; $i++) {
            $response = $httpGet($httpPort, ['workload' => 'w6', 'user' => 'user-a', 'org' => 'org-a', 'sequence' => (string) $i, 'requestId' => $name . '-w6-' . $i]);
            $samples[] = [
                'latencyMs' => round($response['latencyMs'], 4),
                'backendPid' => $response['body']['backendPid'] ?? null,
                'phpWorkerPid' => $response['body']['worker']['pid'] ?? null,
                'transactionOpenAtEnd' => $response['body']['transactionOpenAtEnd'] ?? null,
            ];
        }
    } finally {
        if ($nginx !== null) {
            $stopProcess($nginx);
        }
        $stopProcess($fpm);
    }

    $backendPids = array_values(array_unique(array_map(static fn(array $sample): int => (int) $sample['backendPid'], $samples)));
    return [
        'cell' => $name,
        'requests' => count($samples),
        'backendPids' => $backendPids,
        'distinctBackendPids' => count($backendPids),
        'phpWorkerPids' => array_values(array_unique(array_map(static fn(array $sample): int => (int) $sample['phpWorkerPid'], $samples))),
        'latencyMedianMs' => round($median(array_map(static fn(array $sample): float => (float) $sample['latencyMs'], $samples)), 4),
        'samples' => $samples,
    ];
};

$runHazardCell = static function () use ($runtimeDir, $startProcess, $stopProcess, $httpGet, $waitHealthy): array {
    $port = 19403;
    $bound = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if (is_resource($bound)) {
        fclose($bound);
        throw new RuntimeException('Persistent PDO hazard port is already bound');
    }
    $fpm = $startProcess(['php-fpm8.4', '--nodaemonize', '--fpm-config', $runtimeDir . '/php-fpm-pdo-hazard.conf'], $runtimeDir . '/php-fpm-pdo-hazard-fpm.log');
    $nginx = null;
    try {
        $nginx = $startProcess(['nginx', '-c', $runtimeDir . '/nginx-pdo-hazard.conf'], $runtimeDir . '/php-fpm-pdo-hazard-nginx.log');
        $waitHealthy($port);
        $before = $httpGet($port, ['workload' => 'w6', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'hazard-before']);
        $failure = $httpGet($port, ['workload' => 'w5', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'pdo-hazard']);
        $after = $httpGet($port, ['workload' => 'w6', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'hazard-after']);
        $backendPid = (int) ($after['body']['backendPid'] ?? 0);
        $activity = null;
        $externallyCommittedRows = null;
        if ($backendPid > 0) {
            $pdo = PDO::connect(
                getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
                getenv('HEAVY_WORLD_USER') ?: 'heavy',
                getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
            );
            $statement = $pdo->prepare('SELECT state, wait_event_type, wait_event, query FROM pg_stat_activity WHERE pid = ?');
            $statement->execute([$backendPid]);
            $activity = $statement->fetch() ?: null;
            $externallyCommittedRows = (int) $pdo->query("SELECT count(*) FROM runtime_shift.rs_orders WHERE reference = 'rs-fail-pdo-hazard'")->fetchColumn();
        }
    } finally {
        if ($nginx !== null) {
            $stopProcess($nginx);
        }
        $stopProcess($fpm);
    }

    return [
        'cell' => 'php-fpm-persistent-pdo-unfinished-transaction',
        'before' => [
            'backendPid' => $before['body']['backendPid'] ?? null,
            'transactionOpenAtEnd' => $before['body']['transactionOpenAtEnd'] ?? null,
        ],
        'failure' => [
            'error' => $failure['body']['error'] ?? null,
            'backendPid' => $failure['body']['backendPid'] ?? null,
            'transactionOpenAtEnd' => $failure['body']['transactionOpenAtEnd'] ?? null,
        ],
        'after' => [
            'backendPid' => $after['body']['backendPid'] ?? null,
            'transactionOpenAtEnd' => $after['body']['transactionOpenAtEnd'] ?? null,
        ],
        'pgStatActivityAfter' => $activity,
        'externallyCommittedRows' => $externallyCommittedRows,
    ];
};

$normal = $runCell('php-fpm-normal-pdo', 19401, $runtimeDir . '/php-fpm-pdo-normal.conf', $runtimeDir . '/nginx-pdo-normal.conf');
$persistent = $runCell('php-fpm-persistent-pdo', 19402, $runtimeDir . '/php-fpm-pdo-persistent.conf', $runtimeDir . '/nginx-pdo-persistent.conf');
$hazard = $runHazardCell();

if ($persistent['distinctBackendPids'] !== 1) {
    throw new RuntimeException('Persistent PDO did not reuse one PostgreSQL backend inside one FPM worker');
}
if ($normal['distinctBackendPids'] <= 1) {
    throw new RuntimeException('Normal PDO unexpectedly reused one PostgreSQL backend across every request');
}
if (count($persistent['phpWorkerPids']) !== 1 || count($normal['phpWorkerPids']) !== 1) {
    throw new RuntimeException('Probe did not execute inside one FPM worker per cell');
}
if (($hazard['before']['backendPid'] ?? null) !== ($hazard['after']['backendPid'] ?? null)) {
    throw new RuntimeException('Persistent PDO hazard did not reuse the same backend');
}
if (($hazard['failure']['transactionOpenAtEnd'] ?? false) !== true) {
    throw new RuntimeException('Persistent PDO hazard did not create the intended unfinished transaction');
}
if (($hazard['after']['transactionOpenAtEnd'] ?? true) !== false || (($hazard['pgStatActivityAfter']['state'] ?? null) !== 'idle') || (($hazard['externallyCommittedRows'] ?? -1) !== 0)) {
    throw new RuntimeException('Persistent PDO hazard left an open or committed transaction visible after reuse');
}

$artifact = [
    'suite' => 'runtime-shift-persistent-pdo',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'phpFpm' => trim((string) shell_exec('php-fpm8.4 -v 2>/dev/null | head -1')),
        'postgres' => getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
    ],
    'measurementModel' => 'one nginx + one static PHP-FPM worker per cell; one unmeasured W6 warmup then 12 sequential W6 backend-identity requests; no concurrency; timings are evidence but backend-pid identity is the structural result',
    'cells' => [$normal, $persistent],
    'unfinishedTransactionControl' => $hazard,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo 'wrote ', $out, "\n";
