<?php

declare(strict_types=1);

use HeavyWorld\DiCost\GraphGenerator;
use Symfony\Component\DependencyInjection\ContainerBuilder as SymfonyBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['out::', 'requests::', 'size::']);
$out = (string) ($options['out'] ?? 'benchmarks/results/runtime-shift-amortization.json');
$requests = max(3, (int) ($options['requests'] ?? 20));
$size = max(10, (int) ($options['size'] ?? 50));
$rootDir = dirname(__DIR__);
$rr = $rootDir . '/runtime/bin/rr';
if (!is_executable($rr)) {
    throw new RuntimeException('Missing runtime/bin/rr; run bin/runtime-shift-download-runtimes.php');
}

$namespace = 'RuntimeShiftDi' . bin2hex(random_bytes(3));
$graph = GraphGenerator::generate('mixed', $size, $namespace);
$sfDir = $graph['dir'] . '/sf-compiled';
mkdir($sfDir, 0777, true);
$sfClass = 'SfContainer' . $namespace;
$compileStarted = hrtime(true);
$builder = new SymfonyBuilder();
foreach ($graph['services'] as $service) {
    $definition = new Definition($service);
    $definition->setAutowired(true);
    $definition->setPublic($service === $graph['root']);
    $builder->setDefinition($service, $definition);
}
$builder->compile();
file_put_contents($sfDir . '/container.php', (new PhpDumper($builder))->dump(['class' => $sfClass, 'namespace' => 'SfDump']));
$symfonyCompileMs = (hrtime(true) - $compileStarted) / 1e6;
file_put_contents($graph['dir'] . '/services.json', json_encode($graph['services']));

$write = static function (string $file, string $content): void {
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, $content);
};
$runtimeDir = $rootDir . '/runtime/runtime-shift-generated';
$rrConfig = static function (int $port) use ($rootDir): string {
    $worker = $rootDir . '/experiments/runtime-shift/application/di-rr-worker.php';
    return <<<YAML
version: "3"
server:
    command: "php8.4 -d opcache.enable_cli=1 -d opcache.jit=disable -d zend.assertions=-1 {$worker}"
http:
    address: "127.0.0.1:{$port}"
    middleware: []
    pool:
        num_workers: 1
        max_jobs: 0
        allocate_timeout: 10s
        destroy_timeout: 10s
logs:
    mode: production
    level: error
YAML;
};

$http = static function (int $port): array {
    $url = "http://127.0.0.1:$port/";
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 5]]));
    if (!is_string($body) || !is_array($json = json_decode($body, true))) {
        throw new RuntimeException('Invalid amortization response: ' . substr((string) $body, 0, 200));
    }
    return $json;
};
$waitPort = static function (int $port): void {
    $deadline = microtime(true) + 5;
    do {
        $socket = @fsockopen('127.0.0.1', $port);
        if (is_resource($socket)) {
            fclose($socket);
            return;
        }
        usleep(30000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Port not ready: ' . $port);
};
$stop = static function (array $processes): void {
    foreach ($processes as [$process, $pipes]) {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
};

$median = static function (array $values): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    return (float) $values[intdiv(count($values), 2)];
};
$percentile = static function (array $values, float $quantile): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $index = max(0, min(count($values) - 1, (int) ceil(count($values) * $quantile) - 1));
    return (float) $values[$index];
};
$roundSeries = static function (array $values): array {
    return array_map(static fn(float $value): float => round($value, 4), $values);
};

$variants = ['direct', 'kaly', 'symfony'];
$cells = [];
$port = 19120;
foreach ($variants as $variant) {
    foreach ([false, true] as $rebuild) {
        $configPath = $runtimeDir . '/rr-di-' . $variant . ($rebuild ? '-rebuilt' : '-persistent') . '.yaml';
        $write($configPath, $rrConfig($port));
        $baseEnv = is_array(getenv()) ? getenv() : [];
        $env = array_merge($baseEnv, [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => getenv('HOME') ?: '/tmp',
            'DI_GRAPH_DIR' => $graph['dir'],
            'DI_NAMESPACE' => $namespace,
            'DI_ROOT' => $graph['root'],
            'DI_VARIANT' => $variant,
            'DI_REBUILD' => $rebuild ? '1' : '0',
        ]);
        $spawnedAt = microtime(true);
        $process = proc_open([$rr, 'serve', '-c', $configPath], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', $configPath . '.log', 'a']], $pipes, $rootDir, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start RoadRunner DI cell');
        }
        try {
            $waitPort($port);
            $workerReadyAt = microtime(true);
            $rows = [];
            $latencies = [];
            for ($i = 0; $i < $requests; $i++) {
                $started = microtime(true);
                $rows[] = $http($port);
                $latencies[] = (microtime(true) - $started) * 1000;
            }
            $first = $rows[0];
            $steady = array_slice($rows, 2);
            $steadyLatencies = array_slice($latencies, 2);
            $steadyRootResolution = array_map(static fn(array $r): float => (float) $r['phasesMs']['rootResolution'], $steady);
            $samePid = count(array_unique(array_column($rows, 'workerPid'))) === 1;
            $sameRoot = $rebuild ? null : count(array_filter(array_column($rows, 'rootSameAsFirstRequest'))) === count($rows);
            $cells[$variant . ':' . ($rebuild ? 'rebuilt' : 'persistent')] = [
                'variant' => $variant,
                'containerLifecycle' => $rebuild ? 'rebuilt per request' : 'hot container reused',
                'processColdMs' => round(($workerReadyAt - $spawnedAt) * 1000, 3),
                'processColdModel' => 'process spawn plus TCP readiness; conservative upper bound, not a precise PHP boot phase',
                'requests' => $requests,
                'sameWorker' => $samePid,
                'sameRootAcrossRequests' => $sameRoot,
                'firstRequest' => [
                    'latencyMs' => round($latencies[0], 3),
                    'processBootstrapMs' => $first['processBootstrapMs'],
                    'autoloadMs' => $first['autoloadMs'],
                    'phasesMs' => $first['phasesMs'],
                    'resolutionInstantiations' => $first['resolutionInstantiations'],
                    'memoryBytes' => $first['memoryBytes'],
                ],
                'steadyState' => [
                    'latencyMedianMs' => round($median($steadyLatencies), 3),
                    'latencyP95Ms' => round($percentile($steadyLatencies, 0.95), 3),
                    'latencySamplesMs' => $roundSeries($steadyLatencies),
                    'rootResolutionMedianMs' => round($median($steadyRootResolution), 4),
                    'rootResolutionP95Ms' => round($percentile($steadyRootResolution, 0.95), 4),
                    'rootResolutionSamplesMs' => $roundSeries($steadyRootResolution),
                    'cleanupMedianMs' => round($median(array_map(static fn(array $r): float => (float) $r['phasesMs']['requestCleanup'], $steady)), 4),
                    'definitionsMedianMs' => round($median(array_map(static fn(array $r): float => (float) $r['phasesMs']['definitions'], $steady)), 4),
                    'containerBuildMedianMs' => round($median(array_map(static fn(array $r): float => (float) $r['phasesMs']['containerBuild'], $steady)), 4),
                    'resolutionInstantiationMedian' => round($median(array_map(static fn(array $r): float => (float) $r['resolutionInstantiations'], $steady)), 1),
                    'memoryEndBytes' => end($rows)['memoryBytes'],
                    'memoryGrowthAfterFirstBytes' => max(0, (int) end($rows)['memoryBytes'] - (int) $first['memoryBytes']),
                ],
            ];
        } finally {
            $stop([[$process, $pipes ?? []]]);
        }
        $port++;
    }
}

$artifact = [
    'suite' => 'runtime-shift-amortization',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'phpCliHarness' => PHP_VERSION,
        'phpCliRoadRunner' => trim((string) shell_exec("php8.4 -r 'echo PHP_VERSION;' 2>/dev/null")),
        'roadrunner' => trim((string) shell_exec(escapeshellarg($rr) . ' --version 2>/dev/null')),
        'kalyDi' => Composer\InstalledVersions::getVersion('lekoala/kaly-di'),
        'symfonyDi' => Composer\InstalledVersions::getVersion('symfony/dependency-injection'),
        'opcache' => 'cli enabled for workers, JIT disabled, assertions disabled',
    ],
    'graph' => [
        'shape' => 'mixed',
        'size' => $size,
        'services' => count($graph['services']),
        'symfonyCompileMs' => round($symfonyCompileMs, 3),
        'symfonyCompiledBytes' => (int) filesize($sfDir . '/container.php'),
    ],
    'lifecycleModel' => [
        'processCold' => 'new PHP worker process',
        'runtimeWarm' => 'PHP and OPcache already initialized; PHP engine warm-up is not separately observable from userland',
        'containerHot' => 'definitions/container and resolved root graph retained by the worker',
        'steadyState' => 'requests after the first two requests',
    ],
    'measurementModel' => 'sequential local HTTP requests against one persistent RoadRunner worker per cell; timings are environment-dependent, instantiation counts are structural',
    'cells' => $cells,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ', $out, "\n";
