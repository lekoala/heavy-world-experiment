<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$options = getopt('', ['out::', 'requests::']);
$out = (string) ($options['out'] ?? $root . '/benchmarks/results/runtime-shift-concurrency.json');
$totalRequests = max(32, (int) ($options['requests'] ?? 96));
$franken = $root . '/runtime/bin/frankenphp-1.9.1-gnu';
$rr = $root . '/runtime/bin/rr';
if (!is_executable($franken) || !is_executable($rr)) {
    throw new RuntimeException('Missing runtime binaries; run bin/runtime-shift-download-runtimes.php');
}
$runtimeDir = $root . '/runtime/runtime-shift-concurrency';
if (!is_dir($runtimeDir)) {
    mkdir($runtimeDir, 0777, true);
}

$write = static function (string $path, string $contents): void {
    file_put_contents($path, $contents);
};
$caddy = static function (int $port, int $workers) use ($root): string {
    $worker = $root . '/experiments/runtime-shift/application/franken-worker.php';
    $appRoot = $root . '/experiments/runtime-shift/application';
    return <<<CADDY
{
    admin off
    frankenphp {
        worker {
            file {$worker}
            num {$workers}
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
$rrConfig = static function (int $port, int $workers) use ($root): string {
    $worker = $root . '/experiments/runtime-shift/application/rr-worker.php';
    return <<<YAML
version: "3"
server:
    command: "php8.4 -d opcache.enable_cli=1 -d opcache.jit=disable -d zend.assertions=-1 {$worker}"
http:
    address: "127.0.0.1:{$port}"
    middleware: []
    pool:
        num_workers: {$workers}
        max_jobs: 0
        allocate_timeout: 10s
        destroy_timeout: 10s
logs:
    mode: production
    level: error
YAML;
};
$start = static function (array $command, string $log) use ($root): array {
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, [
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
        'RUNTIME_SHIFT_STRATEGY' => 's3',
    ]);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start runtime');
    }
    return [$process, $pipes];
};
$stop = static function (array $started): void {
    [$process, $pipes] = $started;
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    proc_terminate($process);
    proc_close($process);
};
$waitPort = static function (int $port): void {
    $deadline = microtime(true) + 8;
    do {
        $socket = @fsockopen('127.0.0.1', $port);
        if (is_resource($socket)) {
            fclose($socket);
            return;
        }
        usleep(40000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Port not ready ' . $port);
};
$url = static fn(int $port, int $i): string => 'http://127.0.0.1:' . $port . '/?' . http_build_query([
    'workload' => ['w0', 'w1', 'w2', 'w3', 'w4', 'w5'][$i % 6],
    'user' => $i % 2 === 0 ? 'user-a' : 'user-b',
    'org' => $i % 2 === 0 ? 'org-a' : 'org-b',
    'sequence' => (string) $i,
    'requestId' => 'concurrency-' . $port . '-' . $i,
]);
$getJson = static function (string $url): string {
    $deadline = microtime(true) + 5;
    do {
        $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]));
        if (is_string($body) && json_decode($body, true) !== null) {
            return $body;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Runtime did not return JSON for warmup');
};
$decodeRows = static function (array $rows): array {
    $decoded = [];
    foreach ($rows as $row) {
        $body = json_decode((string) $row['body'], true);
        if (!is_array($body)) {
            throw new RuntimeException('Invalid concurrent response');
        }
        $decoded[] = ['latencyMs' => $row['latencyMs'], 'body' => $body];
    }
    return $decoded;
};
$sequential = static function (int $port, int $count) use ($url, $decodeRows): array {
    $rows = [];
    $started = microtime(true);
    for ($i = 0; $i < $count; $i++) {
        $one = microtime(true);
        $body = file_get_contents($url($port, $i), false, stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]));
        $rows[] = ['latencyMs' => (microtime(true) - $one) * 1000, 'body' => $body];
    }
    return ['wallMs' => (microtime(true) - $started) * 1000, 'rows' => $decodeRows($rows)];
};
$concurrent = static function (int $port, int $count, int $concurrency) use ($url, $decodeRows): array {
    $rows = [];
    $started = microtime(true);
    for ($offset = 0; $offset < $count; $offset += $concurrency) {
        $multi = curl_multi_init();
        $handles = [];
        for ($i = $offset; $i < min($count, $offset + $concurrency); $i++) {
            $handle = curl_init($url($port, $i));
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
            curl_multi_add_handle($multi, $handle);
            $handles[$i] = $handle;
        }
        do {
            $status = curl_multi_exec($multi, $active);
            if ($active && $status === CURLM_OK) {
                curl_multi_select($multi, 0.2);
            }
        } while ($active && $status === CURLM_OK);
        foreach ($handles as $i => $handle) {
            $rows[] = ['latencyMs' => (float) curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000, 'body' => curl_multi_getcontent($handle)];
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
    }
    return ['wallMs' => (microtime(true) - $started) * 1000, 'rows' => $decodeRows($rows)];
};
$percentile = static function (array $values, float $q): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    return (float) $values[max(0, min(count($values) - 1, (int) ceil($q * count($values)) - 1))];
};

$cells = [];
$port = 19140;
foreach (['r4' => 'frankenphp', 'r6' => 'roadrunner'] as $runtime => $kind) {
    foreach ([1, 2] as $workers) {
        $config = $runtimeDir . '/' . $runtime . '-' . $workers . ($kind === 'frankenphp' ? '.caddy' : '.yaml');
        $write($config, $kind === 'frankenphp' ? $caddy($port, $workers) : $rrConfig($port, $workers));
        foreach ([1, 4] as $concurrency) {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/runtime-shift-setup.php') . ' >/dev/null');
            $started = $start($kind === 'frankenphp' ? [$franken, 'run', '--adapter', 'caddyfile', '--config', $config] : [$rr, 'serve', '-c', $config], $config . '.log');
            try {
                $waitPort($port);
                $getJson($url($port, 0));
                $result = $concurrency === 1 ? $sequential($port, $totalRequests) : $concurrent($port, $totalRequests, $concurrency);
                $latencies = array_map(static fn(array $r): float => (float) $r['latencyMs'], $result['rows']);
                $errors = count(array_filter($result['rows'], static fn(array $r): bool => isset($r['body']['error'])));
                $workerKeys = [];
                foreach ($result['rows'] as $row) {
                    $worker = $row['body']['worker'] ?? [];
                    $workerKeys[(string) ($worker['pid'] ?? '') . '/' . (string) ($worker['bootId'] ?? '')] = true;
                }
                $cells[] = [
                    'runtime' => $runtime,
                    'workers' => $workers,
                    'clientConcurrency' => $concurrency,
                    'requests' => $totalRequests,
                    'throughputPerSecond' => round($totalRequests / ((float) $result['wallMs'] / 1000), 2),
                    'p50Ms' => round($percentile($latencies, 0.5), 4),
                    'p95Ms' => round($percentile($latencies, 0.95), 4),
                    'p99Ms' => round($percentile($latencies, 0.99), 4),
                    'distinctWorkerBoots' => count($workerKeys),
                    'applicationErrorCount' => $errors,
                    'wallMs' => round((float) $result['wallMs'], 3),
                ];
            } finally {
                $stop($started);
            }
        }
        $port++;
    }
}

$artifact = [
    'suite' => 'runtime-shift-concurrency',
    'generatedAt' => gmdate('c'),
    'measurementModel' => 'separate concurrency/worker-count probe: persistent correct strategy S3, sequential batches of concurrent local HTTP requests, mixed W0-W5 workload; not part of the main one-worker matrix',
    'environment' => [
        'frankenphp' => trim((string) shell_exec(escapeshellarg($franken) . ' version 2>/dev/null')),
        'roadrunner' => trim((string) shell_exec(escapeshellarg($rr) . ' --version 2>/dev/null')),
    ],
    'cells' => $cells,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ', $out, "\n";
