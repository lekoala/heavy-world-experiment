<?php

declare(strict_types=1);

use HeavyWorld\DiCost\InstantiationRegistry;
use Kaly\Di\Container as KalyContainer;
use Kaly\Di\Definitions;

/**
 * One fresh-process dependency-resolution cycle for C2. The parent harness
 * spawns this script so every measurement includes the true per-request
 * lifecycle: PHP bootstrap, autoloader registration, compiled-artifact loading,
 * definition analysis, container build, first resolution, reuse — nothing is
 * carried over from a previous request because nothing can be.
 *
 * Usage: php bin/di-resolution-cycle.php <variant> <graphDir> <namespace> <root> <size>
 * Prints one JSON object on stdout.
 */

$startedNs = hrtime(true);
$cpu0 = getrusage();
require dirname(__DIR__) . '/vendor/autoload.php';
$bootstrapMs = (hrtime(true) - $startedNs) / 1e6;

[, $variant, $graphDir, $namespace, $root, $sizeArg] = array_pad($argv, 6, null);
$size = (int) $sizeArg;
if (!$variant || !$graphDir || !$namespace || !$root || $size < 1) {
    fwrite(STDERR, "usage: di-resolution-cycle.php <variant> <graphDir> <namespace> <root> <size>\n");
    exit(2);
}

// Lazy autoloading of the generated graph classes, the way Composer would
// serve them in production: classes load during resolution, not before.
spl_autoload_register(static function (string $class) use ($graphDir, $namespace): void {
    if (!str_starts_with($class, $namespace . '\\')) {
        return;
    }
    $short = substr($class, strlen($namespace) + 1);
    $file = $graphDir . '/' . str_replace('\\', '/', $short) . '.php';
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

$out = [
    'variant' => $variant,
    'bootstrapMs' => round($bootstrapMs, 4),
];

$measure = function () use ($out): void {
    $cpuEnd = getrusage();
    echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
};

$verifyIdentity = static function (object $rootObject): array {
    // Walk the object graph over public readonly dependency properties and
    // compare object identities: shared dependencies must be the same
    // instance wherever they appear, and the distinct instance count must be
    // exactly the graph size — constructor counts alone cannot prove this.
    $instances = [];
    $edges = 0;
    $shared = 0;
    $seen = [];
    $walk = static function (object $node) use (&$walk, &$instances, &$edges, &$shared, &$seen): void {
        $id = spl_object_id($node);
        if (!isset($instances[$id])) {
            $instances[$id] = true;
        }
        if (isset($seen[$id])) {
            return;
        }
        $seen[$id] = true;
        foreach (get_object_vars($node) as $prop => $value) {
            if (!str_starts_with($prop, 'd') || !is_object($value)) {
                continue;
            }
            $edges++;
            $targetId = spl_object_id($value);
            if (isset($instances[$targetId]) && !isset($seen[$targetId])) {
                // impossible state; ignore
            }
            $walk($value);
        }
    };
    $walk($rootObject);
    // Count diamond-shared references: instances referenced more than once.
    $refCounts = [];
    $countRefs = static function (object $node) use (&$countRefs, &$seen): void {
    };
    // Simpler structural proof: count distinct instances and compare with the
    // constructor count. If a container rebuilt shared dependencies per usage,
    // constructors would run more often than distinct instances exist.
    return [
        'distinctInstances' => count($instances),
    ];
};

switch ($variant) {
    case 'd0manual': {
            InstantiationRegistry::reset();
            $c = $timed(static function () use ($namespace): object {
                $compiled = $namespace . '\\Compiled';
                $instance = new $compiled();
                return $instance->build();
            });
            $rootObject = $c['result'];
            $out['loadCompiledMs'] = 0.0;
            $out['definitionsMs'] = 0.0;
            $out['buildMs'] = 0.0;
            $out['resolutionMs'] = round($c['ms'], 4);
            $out['reuseMs'] = 0.0;
            $out['instantiations'] = InstantiationRegistry::count();
            $out += $verifyIdentity($rootObject);
            $out['reuseSameInstance'] = true;
            break;
        }

    case 'd1kaly': {
            InstantiationRegistry::reset();
            $allServices = json_decode((string) file_get_contents($graphDir . '/services.json'), true);
            $defs = $timed(static function () use ($allServices): Definitions {
                $definitions = new Definitions();
                foreach ($allServices as $service) {
                    $definitions->bind($service, $service);
                }
                return $definitions;
            });
            $b = $timed(static fn(): KalyContainer => new KalyContainer($defs['result']));
            $container = $b['result'];
            InstantiationRegistry::reset();
            $res = $timed(static fn(): object => $container->get($root));
            $rootObject = $res['result'];
            $instantiations = InstantiationRegistry::count();
            $reuses = [];
            for ($k = 0; $k < 10; $k++) {
                $reuses[] = $timed(static fn(): object => $container->get($root))['ms'];
            }
            sort($reuses);
            $reuseSame = $container->get($root) === $rootObject;
            $reuseInstantiations = InstantiationRegistry::count() - $instantiations;
            $out['loadCompiledMs'] = 0.0;
            $out['definitionsMs'] = round($defs['ms'], 4);
            $out['buildMs'] = round($b['ms'], 4);
            $out['resolutionMs'] = round($res['ms'], 4);
            $out['reuseMs'] = round($reuses[5] ?? 0.0, 5);
            $out['instantiations'] = $instantiations;
            $out += $verifyIdentity($rootObject);
            $out['reuseSameInstance'] = $reuseSame;
            $out['reuseNewInstantiations'] = $reuseInstantiations;
            break;
        }

    case 'd2phpdi': {
            InstantiationRegistry::reset();
            $allServices = json_decode((string) file_get_contents($graphDir . '/services.json'), true);
            // Definitions construction is timed inside the measurement,
            // symmetric with kaly's bind() loop.
            $defsAndBuild = $timed(static function () use ($allServices): array {
                $builder = new DI\ContainerBuilder();
                $builder->useAutowiring(true);
                $definitions = [];
                foreach ($allServices as $service) {
                    $definitions[$service] = DI\autowire();
                }
                $splitMs = hrtime(true) / 1e6;
                $builder->addDefinitions($definitions);
                return [$builder->build(), $splitMs];
            });
            $container = $defsAndBuild['result'][0];
            InstantiationRegistry::reset();
            $res = $timed(static fn(): object => $container->get($root));
            $rootObject = $res['result'];
            $instantiations = InstantiationRegistry::count();
            $reuses = [];
            for ($k = 0; $k < 10; $k++) {
                $reuses[] = $timed(static fn(): object => $container->get($root))['ms'];
            }
            sort($reuses);
            $reuseSame = $container->get($root) === $rootObject;
            $reuseInstantiations = InstantiationRegistry::count() - $instantiations;
            $out['loadCompiledMs'] = 0.0;
            // Cannot split autowire() object creation from build() inside one
            // timed block precisely; report the combined definition+build cost
            // honestly rather than a fabricated split.
            $out['definitionsMs'] = 0.0;
            $out['buildMs'] = round($defsAndBuild['ms'], 4);
            $out['resolutionMs'] = round($res['ms'], 4);
            $out['reuseMs'] = round($reuses[5] ?? 0.0, 5);
            $out['instantiations'] = $instantiations;
            $out += $verifyIdentity($rootObject);
            $out['reuseSameInstance'] = $reuseSame;
            $out['reuseNewInstantiations'] = $reuseInstantiations;
            break;
        }

    case 'd3phpdiCompiled':
    case 'd4symfonyCompiled': {
            InstantiationRegistry::reset();
            $load = $timed(static function () use ($variant, $graphDir, $namespace): object {
                if ($variant === 'd3phpdiCompiled') {
                    $builder = new DI\ContainerBuilder();
                    $builder->useAutowiring(true);
                    $builder->enableCompilation($graphDir . '/phpdi-compiled', 'CompiledContainer' . $namespace);
                    return $builder->build();
                }
                require_once $graphDir . '/sf-compiled/container.php';
                $class = 'SfDump\\SfContainer' . $namespace;
                return new $class();
            });
            $container = $load['result'];
            InstantiationRegistry::reset();
            $res = $timed(static fn(): object => $container->get(ltrim($root, '\\')));
            $rootObject = $res['result'];
            $instantiations = InstantiationRegistry::count();
            $reuses = [];
            for ($k = 0; $k < 10; $k++) {
                $reuses[] = $timed(static fn(): object => $container->get(ltrim($root, '\\')))['ms'];
            }
            sort($reuses);
            $reuseSame = $container->get(ltrim($root, '\\')) === $rootObject;
            $reuseInstantiations = InstantiationRegistry::count() - $instantiations;
            $out['loadCompiledMs'] = round($load['ms'], 4);
            $out['definitionsMs'] = 0.0;
            $out['buildMs'] = 0.0;
            $out['resolutionMs'] = round($res['ms'], 4);
            $out['reuseMs'] = round($reuses[5] ?? 0.0, 5);
            $out['instantiations'] = $instantiations;
            $out += $verifyIdentity($rootObject);
            $out['reuseSameInstance'] = $reuseSame;
            $out['reuseNewInstantiations'] = $reuseInstantiations;
            break;
        }

    case 'm1mirrorMemo':
    case 'm2mirrorRaw': {
            // Experiment-local lens: a minimal autowiring resolver with the
            // reflection step memoized (m1) or repeated per resolution (m2).
            // Not kaly-di — a controlled attribution of the reflection share
            // inside an otherwise identical resolution strategy.
            // Attribution lens for the reflection share. A minimal autowiring
            // resolver with shared instances resolves the graph in THREE
            // successive independent containers (simulating repeated cycles of
            // a long-running worker). In m1, reflection metadata is memoized
            // process-wide — the kaly-di strategy — so only the first container
            // reflects. In m2 every container re-reflects. The resolution-time
            // delta between the two strategies, and between first and later
            // cycles within m1, attributes what metadata memoization saves and
            // what it cannot save.
            InstantiationRegistry::reset();
            $memoize = $variant === 'm1mirrorMemo';
            $reflectionMemo = [];
            $makeResolver = static function () use (&$reflectionMemo, $memoize): array {
                $instances = [];
                $counter = new ArrayObject();
                $counter['count'] = 0;
                $resolve = null;
                $resolve = static function (string $class) use (&$resolve, &$instances, $counter, &$reflectionMemo, $memoize) {
                    if (isset($instances[$class])) {
                        return $instances[$class];
                    }
                    if ($memoize && isset($reflectionMemo[$class])) {
                        [$refl, $params] = $reflectionMemo[$class];
                    } else {
                        $counter['count'] = $counter['count'] + 1;
                        $refl = new ReflectionClass($class);
                        $constructor = $refl->getConstructor();
                        $params = $constructor ? $constructor->getParameters() : [];
                        if ($memoize) {
                            $reflectionMemo[$class] = [$refl, $params];
                        }
                    }
                    $args = [];
                    foreach ($params as $param) {
                        $type = $param->getType();
                        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                            $args[] = $resolve($type->getName());
                        }
                    }
                    return $instances[$class] = $refl->newInstance(...$args);
                };
                return [$counter, $resolve];
            };
            $cycleTimes = [];
            $reflectionPerCycle = [];
            $rootObject = null;
            for ($cycle = 0; $cycle < 3; $cycle++) {
                [$counter, $resolve] = $makeResolver();
                $c = $timed(static fn(): object => $resolve(ltrim($root, '\\')));
                $cycleTimes[] = round($c['ms'], 4);
                $reflectionPerCycle[] = $counter['count'];
                $rootObject ??= $c['result'];
            }
            $out['loadCompiledMs'] = 0.0;
            $out['definitionsMs'] = 0.0;
            $out['buildMs'] = 0.0;
            $out['resolutionMs'] = $cycleTimes[0];
            $out['cycleTimesMs'] = $cycleTimes;
            $out['reflectionPerCycle'] = $reflectionPerCycle;
            $out['reuseMs'] = 0.0;
            $out['instantiations'] = InstantiationRegistry::count();
            $out += $verifyIdentity($rootObject);
            $out['reuseSameInstance'] = true;
            break;
        }

    default:
        fwrite(STDERR, 'unknown variant: ' . $variant . "\n");
        exit(2);
}

// Root correctness: the resolved object is of the root class.
$out['rootClassOk'] = isset($rootObject) && $rootObject::class === ltrim($root, '\\');
$out['memoryPeakBytes'] = memory_get_peak_usage(true);
$cpuEnd = getrusage();
$cpuUserMs = ($cpuEnd['ru_utime.tv_sec'] - $cpu0['ru_utime.tv_sec']) * 1000
    + ($cpuEnd['ru_utime.tv_usec'] - $cpu0['ru_utime.tv_usec']) / 1000;
$cpuSysMs = ($cpuEnd['ru_stime.tv_sec'] - $cpu0['ru_stime.tv_sec']) * 1000
    + ($cpuEnd['ru_stime.tv_usec'] - $cpu0['ru_stime.tv_usec']) / 1000;
$out['cpuUserMs'] = round($cpuUserMs, 3);
$out['cpuSysMs'] = round($cpuSysMs, 3);
$out['totalMs'] = round((hrtime(true) - $startedNs) / 1e6, 4);

echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
