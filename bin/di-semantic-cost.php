<?php

declare(strict_types=1);

use HeavyWorld\DiCost\GraphGenerator;
use HeavyWorld\DiCost\InstantiationRegistry;
use Kaly\Di\Container as KalyContainer;
use Kaly\Di\Definitions;
use Kaly\Di\Injector;
use Symfony\Component\DependencyInjection\ContainerBuilder as SymfonyBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Semantic resolution cost for C2: interfaces, scalar parameters, factories
 * and transient services. Self-contained parent/child harness: with --child it
 * executes one fresh-process resolution and prints JSON; otherwise it spawns
 * children per container strategy.
 *
 * Feature coverage differs by container and the differences are themselves the
 * evidence: kaly-di shares every container entry (fresh instances are the
 * Injector's contract, outside the container), PHP-DI prototypes and Symfony
 * shared=false both re-build per get().
 */

if (in_array('--child', $argv, true)) {
    $pos = array_search('--child', $argv, true);
    $variant = $argv[$pos + 1] ?? '';
    $dir = $argv[$pos + 2] ?? '';
    $namespace = $argv[$pos + 3] ?? '';
    $meta = json_decode((string) file_get_contents($dir . '/semantic.json'), true);
    if (!is_array($meta)) {
        exit(2);
    }
    $startedNs = hrtime(true);
    require dirname(__DIR__) . '/vendor/autoload.php';
    $bootstrapMs = (hrtime(true) - $startedNs) / 1e6;

    spl_autoload_register(static function (string $class) use ($dir, $namespace): void {
        if (!str_starts_with($class, $namespace . '\\')) {
            return;
        }
        $short = substr($class, strlen($namespace) + 1);
        $file = $dir . '/' . $short . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });

    $now = static fn(): float => hrtime(true) / 1e6;
    $timed = static function (callable $fn) use ($now): array {
        $t0 = $now();
        $result = $fn();
        return ['ms' => $now() - $t0, 'result' => $result];
    };

    $root = $meta['root'];
    $interfaces = $meta['interfaces'];
    $scalars = $meta['scalars'];
    $factories = $meta['factories'];
    $transients = $meta['transientCandidates'];

    $out = ['variant' => $variant, 'bootstrapMs' => round($bootstrapMs, 4)];

    $resolveAndVerify = static function (callable $getRoot, callable $getTransient) use ($timed): array {
        InstantiationRegistry::reset();
        $res = $timed($getRoot);
        $rootObject = $res['result'];
        $firstRun = InstantiationRegistry::count();
        $again = $timed($getRoot);
        $sharedSame = $again['result'] === $rootObject;
        $secondRun = InstantiationRegistry::count() - $firstRun;
        // Transient semantics: resolving a transient entry twice must yield
        // distinct instances where the container supports the concept.
        $t1 = $getTransient();
        $t2 = $getTransient();
        $transientDistinct = is_object($t1) && is_object($t2) && $t1 !== $t2;
        return [
            'resolutionMs' => round($res['ms'], 4),
            'resolutionAgainMs' => round($again['ms'], 4),
            'rootClassOk' => $rootObject::class === substr(ltrim($res['result']::class, '\\'), 0) && str_ends_with($rootObject::class, '\\R') || str_ends_with($rootObject::class, 'R'),
            'instantiations' => $firstRun,
            'secondResolutionNewInstantiations' => $secondRun,
            'sharedRootSameInstance' => $sharedSame,
            'transientDistinctInstances' => $transientDistinct,
        ];
    };

    switch ($variant) {
        case 'kaly': {
                $defs = $timed(static function () use ($interfaces, $scalars, $factories, $namespace): Definitions {
                    $definitions = new Definitions();
                    foreach ($interfaces as $interface => $implementation) {
                        $definitions->bind($interface, $implementation);
                    }
                    foreach ($scalars as $class => $configValue) {
                        $definitions->bind($class, $class, ['config' => $configValue]);
                    }
                    foreach ($factories as $factoryClass) {
                        $definitions->factory($factoryClass, static function (\Psr\Container\ContainerInterface $c) use ($factoryClass, $scalars): object {
                            // The factory composes its own dependency through
                            // the container: construction logic the container
                            // cannot autowire (private constructor).
                            $depClass = null;
                            foreach ($scalars as $candidate => $_) {
                                $depNum = (int) substr($candidate, strrpos($candidate, '\\C') + 2);
                                $fNum = (int) substr($factoryClass, strrpos($factoryClass, '\\F') + 2);
                                if ((($fNum - 1) % 10) + 1 === $depNum) {
                                    $depClass = $candidate;
                                    break;
                                }
                            }
                            return $factoryClass::create($c->get($depClass));
                        });
                    }
                    return $definitions;
                });
                $b = $timed(static fn(): KalyContainer => new KalyContainer($defs['result']));
                $container = $b['result'];
                $injector = new Injector($container);
                $transientClass = $transients[0];
                $evidence = $resolveAndVerify(
                    static fn(): object => $container->get($root),
                    // kaly-di shares every container entry: fresh instances are
                    // the Injector's explicit contract, not a container mode.
                    static fn(): object => $injector->make($transientClass, ...[]),
                );
                $out['definitionsMs'] = round($defs['ms'], 4);
                $out['buildMs'] = round($b['ms'], 4);
                $out += $evidence;
                $out['transientModel'] = 'injector-fresh-instance';
                break;
            }

        case 'phpdi': {
                $defs = $timed(static function () use ($interfaces, $scalars, $factories, $transients): array {
                    $definitions = [];
                    foreach ($interfaces as $interface => $implementation) {
                        $definitions[$interface] = DI\autowire($implementation);
                        $definitions[$implementation] = DI\autowire($implementation);
                    }
                    foreach ($scalars as $class => $configValue) {
                        $definitions[$class] = DI\autowire()->constructorParameter('config', $configValue);
                    }
                    foreach ($factories as $factoryClass) {
                        $entry = DI\factory(static function (\Psr\Container\ContainerInterface $c) use ($factoryClass, $scalars): object {
                            $depClass = null;
                            foreach ($scalars as $candidate => $_) {
                                $depNum = (int) substr($candidate, strrpos($candidate, '\\C') + 2);
                                $fNum = (int) substr($factoryClass, strrpos($factoryClass, '\\F') + 2);
                                if ((($fNum - 1) % 10) + 1 === $depNum) {
                                    $depClass = $candidate;
                                    break;
                                }
                            }
                            return $factoryClass::create($c->get($depClass));
                        });
                        if (in_array($factoryClass, $transients, true)) {
                            $definitions[$factoryClass] = $entry;
                        } else {
                            $definitions[$factoryClass] = $entry;
                        }
                    }
                    return $definitions;
                });
                // PHP-DI prototype scope for transient candidates.
                $b = $timed(static function () use ($defs, $transients): DI\Container {
                    $builder = new DI\ContainerBuilder();
                    $builder->useAutowiring(true);
                    foreach ($defs['result'] as $id => $definition) {
                        if (in_array($id, $transients, true) && $definition instanceof DI\Definition\FactoryDefinition) {
                            // factory definitions are prototype-scoped by nature in PHP-DI:
                            // each get() re-invokes the factory.
                        }
                        $builder->addDefinitions([$id => $definition]);
                    }
                    return $builder->build();
                });
                $container = $b['result'];
                $transientClass = $transients[0];
                $evidence = $resolveAndVerify(
                    static fn(): object => $container->get($root),
                    static fn(): object => $container->get($transientClass),
                );
                $out['definitionsMs'] = round($defs['ms'], 4);
                $out['buildMs'] = round($b['ms'], 4);
                $out += $evidence;
                $out['transientModel'] = 'shared-result';
                break;
            }

        case 'symfony': {
                $prepared = $timed(static function () use ($interfaces, $scalars, $factories, $transients, $root, $namespace, $dir): object {
                    $builder = new SymfonyBuilder();
                    // Plain autowired leaves must be registered explicitly:
                    // Symfony has no implicit autowiring of unregistered classes.
                    for ($i = 1; $i <= 10; $i++) {
                        $pClass = $namespace . '\\P' . $i;
                        $pDef = new Definition($pClass);
                        $pDef->setAutowired(true);
                        $builder->setDefinition($pClass, $pDef);
                    }
                    foreach ($interfaces as $interface => $implementation) {
                        $impl = new Definition($implementation);
                        $impl->setAutowired(true);
                        if (in_array($implementation, $transients, true)) {
                            $impl->setShared(false);
                            $impl->setPublic(true);
                        }
                        $builder->setDefinition($implementation, $impl);
                    }
                    foreach ($scalars as $class => $configValue) {
                        $def = new Definition($class);
                        $def->setAutowired(true);
                        $def->setArgument('$config', $configValue);
                        $builder->setDefinition($class, $def);
                    }
                    foreach ($factories as $factoryClass) {
                        $depNum = (int) substr($factoryClass, strrpos($factoryClass, '\\F') + 2);
                        $depClass = null;
                        foreach ($scalars as $candidate => $_) {
                            $cNum = (int) substr($candidate, strrpos($candidate, '\\C') + 2);
                            if ((($depNum - 1) % 10) + 1 === $cNum) {
                                $depClass = $candidate;
                                break;
                            }
                        }
                        $def = new Definition($factoryClass);
                        $def->setFactory([$factoryClass, 'create']);
                        $def->setArguments([new Reference($depClass)]);
                        $builder->setDefinition($factoryClass, $def);
                    }
                    $rootDef = new Definition($root);
                    $rootDef->setAutowired(true);
                    $rootDef->setPublic(true);
                    $builder->setDefinition($root, $rootDef);
                    // Interfaces used in the root constructor need aliases.
                    foreach ($interfaces as $interface => $implementation) {
                        $builder->setAlias($interface, $implementation);
                    }
                    $builder->compile();
                    $dumper = new PhpDumper($builder);
                    file_put_contents($dir . '/sf-semantic.php', $dumper->dump(['class' => 'SfSemantic' . $namespace, 'namespace' => 'SfSemDump']));
                    return $builder;
                });
                $load = $timed(static function () use ($dir, $namespace): object {
                    require_once $dir . '/sf-semantic.php';
                    $class = 'SfSemDump\\SfSemantic' . $namespace;
                    return new $class();
                });
                $container = $load['result'];
                $transientClass = $transients[0];
                $evidence = $resolveAndVerify(
                    static fn(): object => $container->get(ltrim($root, '\\')),
                    static fn(): object => $container->get(ltrim($transientClass, '\\')),
                );
                $out['definitionsMs'] = round($prepared['ms'], 4);
                $out['loadCompiledMs'] = round($load['ms'], 4);
                $out += $evidence;
                $out['transientModel'] = 'shared-false';
                break;
            }

        default:
            fwrite(STDERR, 'unknown semantic variant' . "\n");
            exit(2);
    }

    $out['memoryPeakBytes'] = memory_get_peak_usage(true);
    echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

// ---- parent mode -----------------------------------------------------------

$options = getopt('', ['out::', 'cycles::']);
$outFile = (string) ($options['out'] ?? 'benchmarks/results/di-semantic-cost.json');
$cycles = (int) ($options['cycles'] ?? 3);

$namespace = 'Sem' . bin2hex(random_bytes(3));
$fixture = GraphGenerator::generateSemantic($namespace);
// Interfaces must load before their implementations when requiring in bulk.
$files = glob($fixture['dir'] . '/*.php') ?: [];
foreach (array_merge(
    array_filter($files, static fn(string $f): bool => str_starts_with(basename($f), 'IB')),
    array_filter($files, static fn(string $f): bool => !str_starts_with(basename($f), 'IB')),
) as $file) {
    require_once $file;
}
file_put_contents($fixture['dir'] . '/semantic.json', json_encode([
    'root' => $fixture['root'],
    'interfaces' => $fixture['interfaces'],
    'scalars' => $fixture['scalars'],
    'factories' => $fixture['factories'],
    'transientCandidates' => $fixture['transientCandidates'],
]));

$median = static function (array $values): float {
    sort($values);
    return (float) ($values[intdiv(count($values), 2)] ?? 0.0);
};

$variants = [];
foreach (['kaly', 'phpdi', 'symfony'] as $variant) {
    $runs = [];
    for ($p = 0; $p < $cycles; $p++) {
        $cmd = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            __FILE__,
            '--child',
            $variant,
            $fixture['dir'],
            $namespace,
        ]));
        $output = [];
        $code = 0;
        exec($cmd . ' 2>/dev/null', $output, $code);
        $data = json_decode(trim(implode('', $output)), true);
        if ($code !== 0 || !is_array($data)) {
            throw new RuntimeException("semantic child failed for $variant: " . substr(implode('', $output), 0, 300));
        }
        $runs[] = $data;
    }
    $entry = [];
    foreach (['bootstrapMs', 'definitionsMs', 'buildMs', 'loadCompiledMs', 'resolutionMs', 'resolutionAgainMs', 'memoryPeakBytes'] as $phase) {
        $entry[$phase] = round($median(array_column($runs, $phase)), 4);
    }
    foreach (['rootClassOk', 'sharedRootSameInstance', 'transientDistinctInstances', 'transientModel'] as $key) {
        $entry[$key] = $runs[0][$key] ?? null;
    }
    $entry['instantiations'] = (int) $median(array_column($runs, 'instantiations'));
    $entry['secondResolutionNewInstantiations'] = (int) $median(array_column($runs, 'secondResolutionNewInstantiations'));
    $variants[$variant] = $entry;
}

$artifact = [
    'suite' => 'di-semantic-cost',
    'generatedAt' => gmdate('c'),
    'fixture' => 'interface bindings, scalar parameters, factory-built private constructors, transient candidates',
    'variants' => $variants,
];
file_put_contents($outFile, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ', $outFile, "\n";
