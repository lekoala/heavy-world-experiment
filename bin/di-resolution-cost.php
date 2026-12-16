<?php

declare(strict_types=1);

use HeavyWorld\DiCost\GraphGenerator;
use Symfony\Component\DependencyInjection\ContainerBuilder as SymfonyBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * C2 — dependency resolution cost, fresh-process edition. The parent harness
 * generates the service graphs and compiles the artifacts once per cell, then
 * measures every variant in independent PHP processes: nothing is carried over
 * between cycles, which is exactly the per-request deployment model. The child
 * (bin/di-resolution-cycle.php) reports phase timings, memory, CPU, structural
 * instantiation counts and object-identity proofs as JSON.
 */

$options = getopt('', ['out::', 'sizes::', 'cycles::']);
$out = (string) ($options['out'] ?? 'benchmarks/results/di-resolution-cost.json');
$sizes = array_map('intval', explode(',', (string) ($options['sizes'] ?? '10,50,200,500')));
$processes = (int) ($options['cycles'] ?? 3);
$started = microtime(true);

$variants = ['d0manual', 'd1kaly', 'd1kalyProd', 'd2phpdi', 'd3phpdiCompiled', 'd4symfonyCompiled', 'm1mirrorMemo', 'm2mirrorRaw'];

$median = static function (array $values): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    return (float) $values[intdiv(count($values), 2)];
};

$spawn = static function (string $variant, string $dir, string $namespace, string $root, int $size, string $iniFlags = ''): array {
    $cmd = escapeshellarg(PHP_BINARY) . ($iniFlags !== '' ? ' ' . $iniFlags : '') . ' ' . implode(' ', array_map('escapeshellarg', [
        dirname(__FILE__) . '/di-resolution-cycle.php',
        $variant,
        $dir,
        $namespace,
        $root,
        (string) $size,
    ]));
    $output = [];
    $code = 0;
    exec($cmd . ' 2>/dev/null', $output, $code);
    $line = trim(implode('', $output));
    $data = json_decode($line, true);
    if ($code !== 0 || !is_array($data)) {
        // OPcache-less static build notes and warnings must not silently pass.
        throw new RuntimeException("cycle process failed for $variant: " . substr($line, 0, 400));
    }
    return $data;
};

$cells = [];

foreach (['chain', 'star', 'mixed'] as $shape) {
    foreach ($sizes as $size) {
        if ($size > 200 && $shape !== 'mixed') {
            continue;
        }
        $namespace = 'G' . ucfirst($shape) . $size . '_' . bin2hex(random_bytes(2));
        $graph = GraphGenerator::generate($shape, $size, $namespace);
        $dir = $graph['dir'];

        // Unused services: declared everywhere, depended on by nothing.
        $unusedCount = $size * 2;
        $unused = [];
        for ($u = 1; $u <= $unusedCount; $u++) {
            $short = 'X' . $u;
            $code = '<?php namespace ' . $namespace . ";\n"
                . 'class ' . $short . " {\n"
                . "    public function __construct() {\n"
                . '        \HeavyWorld\DiCost\InstantiationRegistry::increment();' . "\n"
                . "    }\n"
                . "}\n";
            file_put_contents($dir . '/' . $short . '.php', $code);
            require_once $dir . '/' . $short . '.php';
            $unused[] = $namespace . '\\' . $short;
        }
        $root = $graph['root'];
        $allServices = array_merge($graph['services'], $unused);
        file_put_contents($dir . '/services.json', json_encode($allServices));

        // ---- upfront compilation, measured once per cell -------------------
        $now = static fn(): float => hrtime(true) / 1e6;

        $t0 = $now();
        $phpdiDir = $dir . '/phpdi-compiled';
        mkdir($phpdiDir, 0777, true);
        $builder = new DI\ContainerBuilder();
        $builder->useAutowiring(true);
        $definitions = [];
        foreach ($allServices as $service) {
            $definitions[$service] = DI\autowire();
        }
        $builder->addDefinitions($definitions);
        $builder->enableCompilation($phpdiDir, 'CompiledContainer' . $namespace);
        $builder->build();
        $phpdiUpfrontMs = $now() - $t0;
        $phpdiBytes = array_sum(array_map('filesize', glob($phpdiDir . '/*.php') ?: []));

        $t0 = $now();
        $sfDir = $dir . '/sf-compiled';
        mkdir($sfDir, 0777, true);
        $sfClass = 'SfContainer' . $namespace;
        $sfBuilder = new SymfonyBuilder();
        foreach ($allServices as $service) {
            $definition = new Symfony\Component\DependencyInjection\Definition($service);
            $definition->setAutowired(true);
            $definition->setPublic($service === $root);
            $sfBuilder->setDefinition($service, $definition);
        }
        $sfBuilder->compile();
        $dumper = new PhpDumper($sfBuilder);
        file_put_contents($sfDir . '/container.php', $dumper->dump(['class' => $sfClass, 'namespace' => 'SfDump']));
        $sfUpfrontMs = $now() - $t0;
        $sfBytes = (int) filesize($sfDir . '/container.php');

        $cell = [
            'shape' => $shape,
            'size' => $size,
            'unusedDeclared' => $unusedCount,
            'compilation' => [
                'phpdi' => ['upfrontMs' => round($phpdiUpfrontMs, 3), 'bytes' => $phpdiBytes],
                'symfony' => ['upfrontMs' => round($sfUpfrontMs, 3), 'bytes' => $sfBytes],
            ],
            'variants' => [],
        ];

        foreach ($variants as $variant) {
            $childVariant = $variant === 'd1kalyProd' ? 'd1kaly' : $variant;
            $iniFlags = $variant === 'd1kalyProd' ? '-d zend.assertions=-1' : '';
            $runs = [];
            for ($p = 0; $p < $processes; $p++) {
                $runs[] = $spawn($childVariant, $dir, $namespace, $root, $size, $iniFlags);
            }
            $phases = ['bootstrapMs', 'loadCompiledMs', 'definitionsMs', 'buildMs', 'resolutionMs', 'reuseMs', 'memoryPeakBytes', 'cpuUserMs', 'cpuSysMs', 'totalMs'];
            $aggregated = [];
            foreach ($phases as $phase) {
                $aggregated[$phase] = round($median(array_column($runs, $phase)), 4);
            }
            $first = $runs[0];
            $aggregated['correct'] = true;
            foreach ($runs as $run) {
                if (($run['rootClassOk'] ?? false) !== true) {
                    $aggregated['correct'] = false;
                }
                if (($run['reuseSameInstance'] ?? true) !== true) {
                    $aggregated['reuseSameInstance'] = false;
                }
            }
            $aggregated['instantiations'] = (int) $median(array_column($runs, 'instantiations'));
            $aggregated['distinctInstances'] = (int) $median(array_column($runs, 'distinctInstances'));
            $aggregated['reuseSameInstance'] = $first['reuseSameInstance'] ?? true;
            $aggregated['reuseNewInstantiations'] = $first['reuseNewInstantiations'] ?? 0;
            if (isset($first['reflectionPerCycle'])) {
                $aggregated['reflectionPerCycle'] = $first['reflectionPerCycle'];
                $aggregated['cycleTimesMs'] = $first['cycleTimesMs'];
            }
            $cell['variants'][$variant] = $aggregated;
        }

        $cells[] = $cell;
        echo "done $shape/$size\n";
    }
}

$artifact = [
    'suite' => 'di-resolution-cost',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'php' => PHP_VERSION,
        'opcache' => function_exists('opcache_get_status') && opcache_get_status() !== false ? 'on' : 'unavailable',
        'kalyDi' => Composer\InstalledVersions::getVersion('lekoala/kaly-di'),
        'phpDi' => Composer\InstalledVersions::getVersion('php-di/php-di'),
        'symfonyDi' => Composer\InstalledVersions::getVersion('symfony/dependency-injection'),
    ],
    'processesPerCell' => $processes,
    'measurementModel' => 'independent PHP process per cycle; nothing carried over between cycles',
    'cells' => $cells,
    'wallMs' => round((microtime(true) - $started) * 1000, 1),
];

$dirOut = dirname($out);
if (!is_dir($dirOut)) {
    mkdir($dirOut, 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ', $out, "\n";
