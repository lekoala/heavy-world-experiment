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
foreach (['s1', 's2', 's3', 's4'] as $strategy) {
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
            $body = $response['body'];
            $applicationTimes[] = (float) ($body['timingMs'] ?? 0.0);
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
    $cells[$strategy] = [
        'strategy' => $strategy,
        'requests' => $requestCount,
        'externalLatencyMedianMs' => round($median($latencies), 4),
        'applicationTimeMedianMs' => round($median($applicationTimes), 4),
        'resetTimeMedianMs' => round($median($resetTimes), 4),
        'resetTimeTotalMs' => round(array_sum($resetTimes), 4),
        'distinctApplicationIds' => count(array_unique($applicationIds)),
        'structuralSums' => $structural,
    ];
}

$artifact = [
    'suite' => 'runtime-shift-strategies',
    'generatedAt' => gmdate('c'),
    'php' => PHP_VERSION,
    'measurementModel' => 'newline-delimited requests to one persistent CLI worker per strategy; server-independent application lifecycle cost; s2 is a negative control, never a valid strategy',
    'cells' => $cells,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ', $out, "\n";
