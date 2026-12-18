<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$options = getopt('', ['out::', 'requests::']);
$out = (string) ($options['out'] ?? $root . '/benchmarks/results/runtime-shift-strategies.json');
$requestCount = max(12, (int) ($options['requests'] ?? 30));
$workloads = ['w0', 'w1', 'w2', 'w3', 'w4', 'w5'];

$roundTrip = static function (array $pipes, array $query): array {
    fwrite($pipes[0], json_encode($query, JSON_THROW_ON_ERROR) . "\n");
    fflush($pipes[0]);
    $line = fgets($pipes[1]);
    if (!is_string($line) || !is_array($decoded = json_decode($line, true))) {
        throw new RuntimeException('Invalid strategy worker response');
    }
    return $decoded;
};
$median = static function (array $values): float {
    sort($values);
    return $values === [] ? 0.0 : (float) $values[intdiv(count($values), 2)];
};

$cells = [];
foreach (['s1', 's2', 's3', 's4', 's5', 's6'] as $strategy) {
    // Reset mutable fixture state before every lifecycle cell. W3 includes
    // cardinality-dependent count queries by design; without a per-cell reset,
    // later strategies would measure larger tables merely because earlier
    // strategies already wrote rows.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/runtime-shift-setup.php') . ' >/dev/null', $setupOutput, $setupCode);
    if ($setupCode !== 0) {
        throw new RuntimeException('Runtime-shift fixture setup failed');
    }
    $process = proc_open(
        'RUNTIME_SHIFT_STRATEGY=' . escapeshellarg($strategy) . ' ' . escapeshellarg(PHP_BINARY) . ' -d zend.assertions=1 ' . escapeshellarg($root . '/experiments/runtime-shift/application/cli-worker.php'),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot spawn strategy worker');
    }
    $latencies = [];
    $applicationTimes = [];
    $latenciesByWorkload = [];
    $applicationTimesByWorkload = [];
    $resetTimes = [];
    $structural = [];
    $applicationIds = [];
    try {
        for ($i = 0; $i < $requestCount; $i++) {
            $started = microtime(true);
            $response = $roundTrip($pipes, [
                'workload' => $workloads[$i % count($workloads)],
                'user' => $i % 2 === 0 ? 'user-a' : 'user-b',
                'org' => $i % 2 === 0 ? 'org-a' : 'org-b',
                'sequence' => (string) $i,
                'requestId' => $strategy . '-' . $i,
            ]);
            $latencies[] = (microtime(true) - $started) * 1000;
            $workload = $workloads[$i % count($workloads)];
            $latenciesByWorkload[$workload][] = end($latencies);
            $body = $response['body'];
            $applicationTimes[] = (float) ($body['timingMs'] ?? 0.0);
            $applicationTimesByWorkload[$workload][] = end($applicationTimes);
            $applicationIds[] = (int) ($body['worker']['applicationId'] ?? 0);
            $delta = $body['metricsDelta'] ?? [];
            $resetTimes[] = (float) ($delta['phasesMs']['reset'] ?? 0.0);
            foreach ($delta as $key => $value) {
                if (is_int($value)) {
                    $structural[$key] = ($structural[$key] ?? 0) + $value;
                }
            }
            foreach (($body['applicationBoot'] ?? []) as $key => $value) {
                if (is_int($value)) {
                    $structural['boot.' . $key] = ($structural['boot.' . $key] ?? 0) + $value;
                }
            }
        }
    } finally {
        foreach ([0, 1, 2] as $pipe) {
            if (isset($pipes[$pipe]) && is_resource($pipes[$pipe])) {
                fclose($pipes[$pipe]);
            }
        }
        proc_close($process);
    }
    $perWorkload = [];
    foreach ($workloads as $workload) {
        $perWorkload[$workload] = [
            'externalLatencyMedianMs' => round($median($latenciesByWorkload[$workload] ?? []), 4),
            'applicationTimeMedianMs' => round($median($applicationTimesByWorkload[$workload] ?? []), 4),
        ];
    }
    $cells[$strategy] = [
        'strategy' => $strategy,
        'requests' => $requestCount,
        'externalLatencyMedianMs' => round($median($latencies), 4),
        'applicationTimeMedianMs' => round($median($applicationTimes), 4),
        'resetTimeMedianMs' => round($median($resetTimes), 4),
        'resetTimeTotalMs' => round(array_sum($resetTimes), 4),
        'distinctApplicationIds' => count(array_unique($applicationIds)),
        'structuralSums' => $structural,
        'perWorkload' => $perWorkload,
    ];
}

$artifact = [
    'suite' => 'runtime-shift-strategies',
    'generatedAt' => gmdate('c'),
    'php' => PHP_VERSION,
    'measurementModel' => 'newline-delimited requests to one persistent CLI worker per strategy; fixture state is rebuilt before every strategy so W3 table cardinality starts equal; server-independent application/resource lifecycle cost; s2 is a negative control, never a valid strategy; s5 rebuilds the application around a reused connection while s6 retains the application and rotates the connection',
    'cells' => $cells,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ', $out, "\n";
