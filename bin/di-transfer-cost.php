<?php

declare(strict_types=1);

use HeavyWorld\DiCost\GraphGenerator;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Phase IV — optimization transfer, C2 replay orchestrator. Spawns fresh PHP
 * processes (bin/di-transfer-cycle.php) for each cell of the matrix:
 *
 *   environments : host (no OPcache) and docker php:8.4-cli with OPcache
 *   sizes        : 50, 200, 500 mixed graphs
 *   registrations: with and without 2N unused registrations
 *   assertions   : zend.assertions=1 (dev) and -1 (prod)
 *   modes        : ref, default@0.7.1, default@0.8.0, noeager@0.8.0
 *
 * Every measured process is a complete fresh lifecycle. Elapsed conclusions
 * use unprofiled runs; zendtop profiling is a separate optional pass.
 */

$options = getopt('', ['out::', 'sizes::', 'samples::', 'envs::']);
$outFile = (string) ($options['out'] ?? 'benchmarks/results/di-transfer-cost.json');
$sizes = array_map('intval', explode(',', (string) ($options['sizes'] ?? '50,200,500')));
$samples = (int) ($options['samples'] ?? 3);
$envs = explode(',', (string) ($options['envs'] ?? 'host,docker-opcache'));
$started = microtime(true);
$root = dirname(__DIR__);

$sources = [
    '071' => $root . '/experiments/di-transfer/sources/071',
    '080' => $root . '/experiments/di-transfer/sources/080',
];
foreach ($sources as $dir) {
    if (!is_dir($dir . '/src')) {
        throw new RuntimeException('pinned sources missing — run php bin/di-transfer-setup.php first');
    }
}

$modes = [
    // key => [mode, sourceKey]; ref is library-independent.
    'ref' => ['ref', null],
    'default071' => ['default', '071'],
    'default080' => ['default', '080'],
    'noeager080' => ['noeager', '080'],
];

$median = static function (array $values): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    return (float) $values[intdiv(count($values), 2)];
};

$spawn = static function (string $mode, ?string $src, string $dir, string $namespace, string $rootSvc, int $size, string $env, int $assertions) use ($root): array {
    $childArgs = [
        $root . '/bin/di-transfer-cycle.php',
        $mode,
        $src ?? '-',
        $dir,
        $namespace,
        $rootSvc,
        (string) $size,
    ];
    $ini = '-d zend.assertions=' . $assertions;
    if ($env === 'docker-opcache') {
        $cmd = array_merge(
            ['docker', 'run', '--rm', '--user', (string) posix_getuid() . ':' . (string) posix_getgid(),
                '-v', $root . ':' . $root,
                '-v', '/tmp:/tmp',
                '-w', $root,
                'php:8.4-cli',
                'php', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', $ini],
            $childArgs
        );
    } else {
        $cmd = array_merge([PHP_BINARY, $ini], $childArgs);
    }
    $command = implode(' ', array_map('escapeshellarg', $cmd));
    $output = [];
    $code = 0;
    exec($command . ' 2>/dev/null', $output, $code);
    $line = trim(implode('', $output));
    $data = json_decode($line, true);
    if ($code !== 0 || !is_array($data)) {
        throw new RuntimeException("child failed for $mode env=$env assert=$assertions: " . substr($line, 0, 400));
    }
    return $data;
};

$metrics = [
    'bootstrapMs', 'definitionsMs', 'buildMs', 'resolutionMs', 'reuseMs',
    'firstLifecycleMs', 'secondLifecycleMs', 'secondLifecycleResolutionMs',
    'autoloadCount', 'autoloadBytes',
    'memoryPeakBytes', 'memoryEndOfCycleBytes', 'cpuUserMs', 'cpuSysMs', 'harnessTotalMs',
];

$cells = [];

foreach ($envs as $env) {
    foreach ($sizes as $size) {
        // One graph per size; unused registrations are extra generated classes
        // merged into services.json per cell.
        $namespace = 'T' . $size . bin2hex(random_bytes(2));
        $graph = GraphGenerator::generate('mixed', $size, $namespace);
        $dir = $graph['dir'];
        $rootSvc = $graph['root'];
        $unused = [];
        for ($u = 1; $u <= $size * 2; $u++) {
            $short = 'X' . $u;
            $code = '<?php namespace ' . $namespace . ";\n"
                . 'class ' . $short . " {\n"
                . "    public function __construct() {\n"
                . '        \HeavyWorld\DiCost\InstantiationRegistry::increment();' . "\n"
                . "    }\n"
                . "}\n";
            file_put_contents($dir . '/' . $short . '.php', $code);
            $unused[] = $namespace . '\\' . $short;
        }

        foreach ([false, true] as $withUnused) {
            $services = $withUnused ? array_merge($graph['services'], $unused) : $graph['services'];
            file_put_contents($dir . '/services.json', json_encode($services));

            foreach ([1, -1] as $assertions) {
                $cellKey = implode('|', [$env, "size$size", $withUnused ? 'unused' : 'used-only', "assert$assertions"]);
                echo "cell $cellKey\n";
                $cell = ['size' => $size, 'unusedRegistrations' => $withUnused ? count($unused) : 0, 'environment' => $env, 'assertions' => $assertions, 'modes' => []];

                // Interleaved measurement: every sample round spawns all
                // variants in rotated order, so systematic ordering effects
                // (cache warmth, CPU frequency drift) cancel across variants
                // instead of accumulating on the first-measured one.
                $modeKeys = array_keys($modes);
                $runsByMode = array_fill_keys($modeKeys, []);
                for ($s = 0; $s < $samples; $s++) {
                    $rotated = array_merge(array_slice($modeKeys, $s % count($modeKeys)), array_slice($modeKeys, 0, $s % count($modeKeys)));
                    foreach ($rotated as $modeKey) {
                        [$mode, $srcKey] = $modes[$modeKey];
                        $src = $srcKey !== null ? $sources[$srcKey] : null;
                        $runsByMode[$modeKey][] = $spawn($mode, $src, $dir, $namespace, $rootSvc, $size, $env, $assertions);
                    }
                }
                foreach ($modes as $modeKey => [$mode, $srcKey]) {
                    $runs = $runsByMode[$modeKey];
                    $agg = ['samples' => $runs];
                    foreach ($metrics as $m) {
                        $agg[$m] = round($median(array_map(static fn(array $r): float => (float) ($r[$m] ?? 0), $runs)), 4);
                    }
                    // Structural evidence is verified per sample by the gate;
                    // these aggregates only summarize the first sample.
                    $agg['instantiations'] = $runs[0]['instantiations'] ?? 0;
                    $agg['distinctInstances'] = $runs[0]['distinctInstances'] ?? 0;
                    $agg['reuseSameInstance'] = $runs[0]['reuseSameInstance'] ?? false;
                    $agg['reuseNewInstantiations'] = $runs[0]['reuseNewInstantiations'] ?? -1;
                    $agg['opcacheActive'] = $runs[0]['opcacheActive'] ?? null;
                    $agg['supportsEagerAssertions'] = $runs[0]['supportsEagerAssertions'] ?? null;
                    $cell['modes'][$modeKey] = $agg;
                }
                $cells[$cellKey] = $cell;
            }
        }
    }
}

// Diagnostic-guarantee probe: where invalid bindings surface per revision
// and policy. Included in the artifact as behavioral evidence.
$probeOutput = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/di-transfer-invalid-probe.php') . ' 2>/dev/null', $probeOutput);
$invalidProbe = json_decode(implode('', $probeOutput), true)['cells'] ?? [];

// Capability probe: eagerAssertions support per revision, recorded once —
// the diagnostic-policy difference is part of the transfer report.
$probe = [];
foreach (['071', '080'] as $rev) {
    $r = $spawn('noeager', $sources[$rev], $dir, $namespace, $rootSvc, $sizes[0], 'host', 1);
    $probe[$rev] = [
        'supportsEagerAssertions' => $r['supportsEagerAssertions'] ?? null,
        'noeagerUnsupported' => $r['unsupported'] ?? false,
    ];
}

$composerLock = json_decode((string) file_get_contents($root . '/composer.lock'), true);
$locked = [];
foreach ($composerLock['packages'] as $p) {
    $locked[$p['name']] = $p['version'];
}

$artifact = [
    'meta' => [
        'experiment' => 'Phase IV — The Optimization Transfer, iteration 1: dependency resolution revisited',
        'phpVersion' => PHP_VERSION,
        'phpBinary' => PHP_BINARY,
        'dockerImage' => 'php:8.4-cli',
        'date' => gmdate('c'),
        'samples' => $samples,
        'sizes' => $sizes,
        'environments' => $envs,
        'wallSeconds' => round(microtime(true) - $started, 2),
        'kalyDiRevisions' => [
            '0.7.1' => 'aa6e088bb3eb7cde6bff104415e7b05375629f57',
            '0.8.0' => '04434e385b51e4d97b5486ae67ccaf833b3276cc',
        ],
        'lockedDependencies' => $locked,
        'eagerAssertionsSupport' => $probe,
        'invalidBindingProbe' => $invalidProbe,
        'note' => 'Elapsed claims use unprofiled fresh processes. Timings are environment-dependent; structural counts are environment-independent.',
    ],
    'cells' => $cells,
];

if (!is_dir(dirname($outFile))) {
    mkdir(dirname($outFile), 0777, true);
}
file_put_contents($outFile, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "artifact written to $outFile (" . round(microtime(true) - $started, 1) . "s)\n";
