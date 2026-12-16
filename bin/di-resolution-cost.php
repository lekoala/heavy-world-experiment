<?php

declare(strict_types=1);

use HeavyWorld\DiCost\GraphGenerator;
use HeavyWorld\DiCost\InstantiationRegistry;
use Kaly\Di\Container as KalyContainer;
use Kaly\Di\Definitions;
use Symfony\Component\DependencyInjection\ContainerBuilder as SymfonyBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * C2 — dependency resolution cost. Compares manual instantiation, kaly-di,
 * PHP-DI (dynamic and compiled) and Symfony DI compiled over synthetic service
 * graphs, separating the four costs: definition analysis, container build,
 * first resolution, instance reuse. A large proportion of services is declared
 * but never used, because real applications pay for definitions their requests
 * do not exercise.
 *
 * Structural evidence: constructor executions (InstantiationRegistry), compiled
 * artifact sizes. Timings are medians and belong in the report, not the gate.
 */

$options = getopt('', ['out::', 'sizes::', 'cycles::']);
$out = (string) ($options['out'] ?? 'benchmarks/results/di-resolution-cost.json');
$sizes = array_map('intval', explode(',', (string) ($options['sizes'] ?? '10,50,200,500')));
$cycleReps = (int) ($options['cycles'] ?? 5);
$started = microtime(true);

$now = static fn(): float => hrtime(true) / 1e6;

/**
 * @param callable():mixed $fn
 * @return array{ms:float,result:mixed}
 */
$timed = static function (callable $fn) use ($now): array {
    $t0 = $now();
    $result = $fn();
    return ['ms' => $now() - $t0, 'result' => $result];
};

$median = static function (array $values): float {
    sort($values);
    return $values[intdiv(count($values), 2)] ?? 0.0;
};

$cells = [];
$variantRuntimes = [];

foreach (['chain', 'star', 'mixed'] as $shape) {
    foreach ($sizes as $size) {
        // Shape matrix: all shapes at small/medium sizes; the large size is
        // the mixed graph only — it is the realistic shape.
        if ($size > 200 && $shape !== 'mixed') {
            continue;
        }
        $namespace = 'G' . ucfirst($shape) . $size . '_' . bin2hex(random_bytes(2));
        $graph = GraphGenerator::generate($shape, $size, $namespace);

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
            file_put_contents($graph['dir'] . '/' . $short . '.php', $code);
            require_once $graph['dir'] . '/' . $short . '.php';
            $unused[] = $namespace . '\\' . $short;
        }
        $root = $graph['root'];
        $allServices = array_merge($graph['services'], $unused);

        $cell = [
            'shape' => $shape,
            'size' => $size,
            'unusedDeclared' => $unusedCount,
            'variants' => [],
        ];

        $verify = static function (object $rootObject, int $expectInstantiations) use ($root): array {
            return [
                'rootClass' => $rootObject::class === ltrim($root, '\\'),
                'instantiations' => InstantiationRegistry::count(),
                'instantiationsMatch' => InstantiationRegistry::count() === $expectInstantiations,
            ];
        };

        // ---- D0: manual instantiation -------------------------------------
        // The generated Compiled class: direct instantiation in dependency
        // order, no container at all. This is the lower bound any container
        // pays over raw object construction.
        InstantiationRegistry::reset();
        $compiledClass = $graph['compiled'];
        $d0cycles = [];
        for ($r = 0; $r < $cycleReps; $r++) {
            InstantiationRegistry::reset();
            $c = $timed(static function () use ($compiledClass) {
                $instance = new $compiledClass();
                return $instance->build();
            });
            $d0cycles[] = $c['ms'];
            $check = $verify($c['result'], $size);
        }
        $cell['variants']['d0manual'] = [
            'upfrontMs' => 0.0,
            'cycleMedianMs' => $median($d0cycles),
            'correct' => $check['rootClass'] && $check['instantiationsMatch'],
            'instantiationsPerCycle' => $check['instantiations'],
        ];

        // ---- D1: kaly-di dynamic -------------------------------------------
        // Upfront: declarations only. Resolution is lazy, autowiring reflects
        // constructor signatures once per process (ReflectionCache).
        $d1 = $timed(static function () use ($allServices): Definitions {
            $defs = new Definitions();
            foreach ($allServices as $service) {
                $defs->bind($service, $service);
            }
            return $defs;
        });
        $d1defs = $d1['result'];
        $d1cycles = [];
        $d1reuse = [];
        $d1buildMs = [];
        for ($r = 0; $r < $cycleReps; $r++) {
            InstantiationRegistry::reset();
            $b = $timed(static fn(): KalyContainer => new KalyContainer($d1defs));
            $container = $b['result'];
            $res = $timed(static fn(): object => $container->get($root));
            $check1 = $verify($res['result'], $size);
            $reuses = [];
            for ($k = 0; $k < 10; $k++) {
                $reuses[] = $timed(static fn(): object => $container->get($root))['ms'];
            }
            $d1buildMs[] = $b['ms'];
            $d1cycles[] = $res['ms'];
            $d1reuse[] = $median($reuses);
        }
        $cell['variants']['d1kaly'] = [
            'upfrontMs' => round($d1['ms'], 3),
            'buildMedianMs' => $median($d1buildMs),
            'coldResolutionMs' => round($d1cycles[0] ?? 0.0, 3),
            'cycleMedianMs' => $median($d1cycles),
            'reuseMedianMs' => $median($d1reuse),
            'correct' => $check1['rootClass'] && $check1['instantiationsMatch'],
            'instantiationsPerCycle' => $check1['instantiations'],
        ];

        // ---- D2: PHP-DI dynamic --------------------------------------------
        $d2defs = [];
        foreach ($allServices as $service) {
            $d2defs[$service] = DI\autowire();
        }
        $d2cycles = [];
        $d2buildMs = [];
        $d2reuse = [];
        for ($r = 0; $r < $cycleReps; $r++) {
            InstantiationRegistry::reset();
            $b = $timed(static function () use ($d2defs): DI\Container {
                $builder = new DI\ContainerBuilder();
                $builder->useAutowiring(true);
                $builder->addDefinitions($d2defs);
                return $builder->build();
            });
            $container = $b['result'];
            $res = $timed(static fn(): object => $container->get($root));
            $check2 = $verify($res['result'], $size);
            $reuses = [];
            for ($k = 0; $k < 10; $k++) {
                $reuses[] = $timed(static fn(): object => $container->get($root))['ms'];
            }
            $d2buildMs[] = $b['ms'];
            $d2cycles[] = $res['ms'];
            $d2reuse[] = $median($reuses);
        }
        $cell['variants']['d2phpdi'] = [
            'upfrontMs' => 0.0,
            'buildMedianMs' => $median($d2buildMs),
            'coldResolutionMs' => round($d2cycles[0] ?? 0.0, 3),
            'cycleMedianMs' => $median($d2cycles),
            'reuseMedianMs' => $median($d2reuse),
            'correct' => $check2['rootClass'] && $check2['instantiationsMatch'],
            'instantiationsPerCycle' => $check2['instantiations'],
        ];

        // ---- D3: PHP-DI compiled --------------------------------------------
        $compileDir = sys_get_temp_dir() . '/dicost-compiled-' . $namespace;
        mkdir($compileDir, 0777, true);
        InstantiationRegistry::reset();
        $d3upfront = $timed(static function () use ($d2defs, $compileDir, $namespace): void {
            $builder = new DI\ContainerBuilder();
            $builder->useAutowiring(true);
            $builder->addDefinitions($d2defs);
            $builder->enableCompilation($compileDir, 'CompiledContainer' . $namespace);
            $builder->build();
        });
        $compiledFiles = glob($compileDir . '/*.php') ?: [];
        $compiledBytes = array_sum(array_map('filesize', $compiledFiles));
        $d3cycles = [];
        $d3buildMs = [];
        $d3reuse = [];
        for ($r = 0; $r < $cycleReps; $r++) {
            InstantiationRegistry::reset();
            // Per-cycle cost in production: the compiled artifact already
            // exists; building the container reads it back.
            $b = $timed(static function () use ($d2defs, $compileDir, $namespace): DI\Container {
                $builder = new DI\ContainerBuilder();
                $builder->useAutowiring(true);
                $builder->addDefinitions($d2defs);
                $builder->enableCompilation($compileDir, 'CompiledContainer' . $namespace);
                return $builder->build();
            });
            $container = $b['result'];
            $res = $timed(static fn(): object => $container->get($root));
            $check3 = $verify($res['result'], $size);
            $reuses = [];
            for ($k = 0; $k < 10; $k++) {
                $reuses[] = $timed(static fn(): object => $container->get($root))['ms'];
            }
            $d3buildMs[] = $b['ms'];
            $d3cycles[] = $res['ms'];
            $d3reuse[] = $median($reuses);
        }
        $cell['variants']['d3phpdiCompiled'] = [
            'upfrontMs' => round($d3upfront['ms'], 3),
            'compiledBytes' => $compiledBytes,
            'buildMedianMs' => $median($d3buildMs),
            'cycleMedianMs' => $median($d3cycles),
            'reuseMedianMs' => $median($d3reuse),
            'correct' => $check3['rootClass'] && $check3['instantiationsMatch'],
            'instantiationsPerCycle' => $check3['instantiations'],
        ];

        // ---- D4: Symfony DI compiled ----------------------------------------
        $sfDir = sys_get_temp_dir() . '/dicost-sf-' . $namespace;
        mkdir($sfDir, 0777, true);
        InstantiationRegistry::reset();
        $sfClass = 'SfContainer' . $namespace;
        $d4upfront = $timed(static function () use ($allServices, $root, $sfDir, $sfClass): void {
            $builder = new SymfonyBuilder();
            foreach ($allServices as $service) {
                $definition = new Symfony\Component\DependencyInjection\Definition($service);
                $definition->setAutowired(true);
                $definition->setPublic($service === $root);
                $builder->setDefinition($service, $definition);
            }
            $builder->compile();
            $dumper = new PhpDumper($builder);
            file_put_contents(
                $sfDir . '/container.php',
                $dumper->dump(['class' => $sfClass, 'namespace' => 'SfDump']),
            );
        });
        require_once $sfDir . '/container.php';
        $sfBytes = filesize($sfDir . '/container.php');
        $sfFullClass = 'SfDump\\' . $sfClass;
        $d4cycles = [];
        $d4buildMs = [];
        $d4reuse = [];
        for ($r = 0; $r < $cycleReps; $r++) {
            InstantiationRegistry::reset();
            $b = $timed(static fn(): object => new $sfFullClass());
            $container = $b['result'];
            $res = $timed(static fn(): object => $container->get(ltrim($root, '\\')));
            $check4 = $verify($res['result'], $size);
            $reuses = [];
            for ($k = 0; $k < 10; $k++) {
                $reuses[] = $timed(static fn(): object => $container->get(ltrim($root, '\\')))['ms'];
            }
            $d4buildMs[] = $b['ms'];
            $d4cycles[] = $res['ms'];
            $d4reuse[] = $median($reuses);
        }
        $cell['variants']['d4symfonyCompiled'] = [
            'upfrontMs' => round($d4upfront['ms'], 3),
            'compiledBytes' => $sfBytes === false ? 0 : $sfBytes,
            'buildMedianMs' => $median($d4buildMs),
            'cycleMedianMs' => $median($d4cycles),
            'reuseMedianMs' => $median($d4reuse),
            'correct' => $check4['rootClass'] && $check4['instantiationsMatch'],
            'instantiationsPerCycle' => $check4['instantiations'],
        ];

        $cells[] = $cell;
        echo "done $shape/$size\n";
    }
}

$artifact = [
    'suite' => 'di-resolution-cost',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'php' => PHP_VERSION,
        'kalyDi' => Composer\InstalledVersions::getVersion('lekoala/kaly-di'),
        'phpDi' => Composer\InstalledVersions::getVersion('php-di/php-di'),
        'symfonyDi' => Composer\InstalledVersions::getVersion('symfony/dependency-injection'),
    ],
    'cycleRepetitions' => $cycleReps,
    'cells' => $cells,
    'wallMs' => round((microtime(true) - $started) * 1000, 1),
];

$dir = dirname($out);
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ', $out, "\n";
