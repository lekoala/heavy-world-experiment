<?php

declare(strict_types=1);

/**
 * Real runtime supervision probe: after an explicit reset failure, the worker
 * script must retire itself and the runtime supervisor must provide a fresh
 * worker boot without manual process replacement by the test.
 */

$root = dirname(__DIR__);
$out = $argv[1] ?? $root . '/benchmarks/results/runtime-shift-worker-supervision.json';
$runtimeDir = $root . '/runtime/runtime-shift';
if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0777, true)) {
    throw new RuntimeException('Cannot create runtime directory');
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$writeFile = static function (string $path, string $contents): void {
    file_put_contents($path, $contents);
};

$franken = $root . '/runtime/bin/frankenphp-1.9.1-gnu';
$rr = $root . '/runtime/bin/rr';
if (!is_executable($franken) || !is_executable($rr)) {
    throw new RuntimeException('Missing runtime binaries; run bin/runtime-shift-download-runtimes.php');
}

$caddyfile = $runtimeDir . '/Caddyfile-supervision';
$writeFile($caddyfile, <<<CADDY
{
    admin off
    frankenphp {
        worker {
            file {$root}/experiments/runtime-shift/application/franken-worker.php
            num 1
        }
        php_ini opcache.enable 1
        php_ini opcache.jit disable
        php_ini zend.assertions -1
    }
}
http://127.0.0.1:19104 {
    root * {$root}/experiments/runtime-shift/application
    rewrite /franken-worker.php
    php_server
}
CADDY);

$rrConfig = $runtimeDir . '/rr-supervision.yaml';
$writeFile($rrConfig, <<<YAML
version: "3"
server:
  command: "php8.4 -d opcache.enable_cli=1 -d opcache.jit=disable -d zend.assertions=-1 {$root}/experiments/runtime-shift/application/rr-worker.php"
http:
  address: 127.0.0.1:19106
  pool:
    num_workers: 1
    max_jobs: 0
    allocate_timeout: 10s
    reset_timeout: 10s
    destroy_timeout: 10s
logs:
  level: error
  mode: production
YAML);

$startProcess = static function (array $command, string $logPath) use ($root) {
    $stdout = fopen($logPath, 'ab');
    if ($stdout === false) {
        throw new RuntimeException('Cannot open runtime log');
    }
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $stdout, 2 => $stdout], $pipes, $root, [
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
        'RUNTIME_SHIFT_STRATEGY' => 's3',
        'HEAVY_WORLD_DSN' => getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        'HEAVY_WORLD_USER' => getenv('HEAVY_WORLD_USER') ?: 'heavy',
        'HEAVY_WORLD_PASSWORD' => getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        'RUNTIME_SHIFT_SCHEMA' => getenv('RUNTIME_SHIFT_SCHEMA') ?: 'runtime_shift',
    ]);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start runtime');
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

$httpRequest = static function (int $port, array $query): array {
    $url = 'http://127.0.0.1:' . $port . '/?' . http_build_query($query);
    $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 1.0, 'ignore_errors' => true]]);
    $http_response_header = [];
    $started = microtime(true);
    $body = @file_get_contents($url, false, $context);
    $elapsedMs = (microtime(true) - $started) * 1000;
    /** @var int|null $status */
    $status = null;
    foreach ($http_response_header as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $matches)) {
            $status = (int) $matches[1];
        }
    }
    $decoded = is_string($body) ? json_decode($body, true) : null;
    return [
        'status' => $status,
        'body' => is_array($decoded) ? $decoded : null,
        'transportOk' => is_string($body),
        'elapsedMs' => round($elapsedMs, 3),
    ];
};

$waitHealthy = static function (int $port) use ($httpRequest): array {
    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        $response = $httpRequest($port, ['workload' => 'w0', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'supervision-before']);
        if (($response['status'] ?? null) === 200 && is_array($response['body'])) {
            return $response;
        }
        usleep(100000);
    }
    throw new RuntimeException('Runtime did not become healthy on port ' . $port);
};

$probeRuntime = static function (string $name, int $port, array $command, bool $expectPidChange) use ($root, $runtimeDir, $startProcess, $stopProcess, $httpRequest, $waitHealthy): array {
    $bound = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if (is_resource($bound)) {
        fclose($bound);
        throw new RuntimeException('Supervision probe port ' . $port . ' is already bound');
    }
    $process = $startProcess($command, $runtimeDir . '/' . $name . '-supervision.log');
    try {
        /** @var array<string,mixed> $before */
        $before = $waitHealthy($port);
        /** @var array<string,mixed> $beforeWorker */
        $beforeWorker = is_array($before['body']['worker'] ?? null) ? $before['body']['worker'] : [];
        $failureStarted = microtime(true);
        $failure = $httpRequest($port, ['workload' => 'w0', 'user' => 'user-a', 'org' => 'org-a', 'resetFailure' => '1', 'requestId' => 'supervision-reset-failure']);
        $attempts = [];
        $recovered = null;
        $deadline = microtime(true) + 8;
        while (microtime(true) < $deadline) {
            $attempt = $httpRequest($port, ['workload' => 'w0', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'supervision-after']);
            /** @var array<string,mixed> $worker */
            $worker = is_array($attempt['body'] ?? null) && is_array($attempt['body']['worker'] ?? null) ? $attempt['body']['worker'] : [];
            $attempts[] = [
                'status' => $attempt['status'],
                'transportOk' => $attempt['transportOk'],
                'workerBootId' => $worker['bootId'] ?? null,
                'workerPid' => $worker['pid'] ?? null,
                'workerReuseAllowed' => is_array($attempt['body'] ?? null) ? ($attempt['body']['workerReuseAllowed'] ?? null) : null,
            ];
            if (($attempt['status'] ?? null) === 200 && is_array($attempt['body']) && (($worker['bootId'] ?? null) !== ($beforeWorker['bootId'] ?? null))) {
                $recovered = $attempt;
                break;
            }
            usleep(100000);
        }
    } finally {
        $stopProcess($process);
    }

    if (($failure['status'] ?? null) !== 503 || (($failure['body']['workerReuseAllowed'] ?? true) !== false)) {
        throw new RuntimeException($name . ' reset failure did not produce a non-reusable 503 response');
    }
    if ($recovered === null) {
        throw new RuntimeException($name . ' supervisor did not provide a replacement worker boot');
    }
    /** @var array<string,mixed> $afterWorker */
    $afterWorker = is_array($recovered['body']['worker'] ?? null) ? $recovered['body']['worker'] : [];
    if ($expectPidChange && (($afterWorker['pid'] ?? null) === ($beforeWorker['pid'] ?? null))) {
        throw new RuntimeException($name . ' replacement process id did not change');
    }

    return [
        'runtime' => $name,
        'beforeWorker' => $beforeWorker,
        'failure' => [
            'status' => $failure['status'],
            'workerReuseAllowed' => $failure['body']['workerReuseAllowed'] ?? null,
        ],
        'recoveryMs' => round((microtime(true) - $failureStarted) * 1000, 3),
        'recoveryAttempts' => $attempts,
        'afterWorker' => $afterWorker,
        'pidChanged' => ($afterWorker['pid'] ?? null) !== ($beforeWorker['pid'] ?? null),
        'bootIdChanged' => ($afterWorker['bootId'] ?? null) !== ($beforeWorker['bootId'] ?? null),
    ];
};

$results = [];
$results[] = $probeRuntime('frankenphp', 19104, [$franken, 'run', '--adapter', 'caddyfile', '--config', $caddyfile], false);
$results[] = $probeRuntime('roadrunner', 19106, [$rr, 'serve', '-c', $rrConfig], true);

foreach ($results as $result) {
    $assert(($result['failure']['workerReuseAllowed'] ?? true) === false, $result['runtime'] . ' did not mark reset failure unsafe');
    $assert(($result['bootIdChanged'] ?? false) === true, $result['runtime'] . ' did not change worker boot identity');
}

$artifact = [
    'suite' => 'runtime-shift-worker-supervision',
    'generatedAt' => gmdate('c'),
    'model' => 'one worker per runtime; the test injects one reset failure and only observes HTTP recovery; it never kills or restarts the worker process manually',
    'results' => $results,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo "runtime-shift worker supervision assertions passed\n";
