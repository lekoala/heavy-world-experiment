<?php

declare(strict_types=1);

use HeavyWorld\DiCost\InstantiationRegistry;
use Kaly\Di\Container as KalyContainer;
use Kaly\Di\Definitions;

/**
 * Phase IV optimization transfer — one fresh-process dependency-resolution
 * cycle against a selectable kaly-di source tree. Mirrors the C2 child
 * (bin/di-resolution-cycle.php) with identical consumer code, so any measured
 * difference between modes is the library's, not the harness's.
 *
 * Usage:
 *   php bin/di-transfer-cycle.php <mode> <kalySrcDir> <graphDir> <namespace> <root> <size>
 *
 * mode:
 *   ref      — reflection-based manual instantiation, library-independent
 *   default  — new Definitions() + Container, identical code for 0.7.1/0.8.0
 *   noeager  — new Definitions(false) when the tree supports eagerAssertions;
 *              exits with an explicit unsupported marker when it does not
 *
 * Prints one JSON object on stdout.
 */

$startedNs = hrtime(true);
$cpu0 = getrusage();

[, $mode, $kalySrc, $graphDir, $namespace, $root, $sizeArg] = array_pad($argv, 7, null);
$size = (int) $sizeArg;
if (!$mode || !$kalySrc || !$graphDir || !$namespace || !$root || $size < 1) {
    fwrite(STDERR, "usage: di-transfer-cycle.php <mode> <kalySrcDir> <graphDir> <namespace> <root> <size>\n");
    exit(2);
}

require dirname(__DIR__) . '/vendor/autoload.php';

// Kaly\Di resolves from the selected pinned source tree BEFORE vendor's copy:
// the same consumer code runs against either library revision, unmodified.
// Registered after the Composer autoloader with prepend so it wins — Composer
// prepends its own loader, so doing this before requiring vendor/autoload.php
// would silently resolve the vendor copy instead.
if ($kalySrc !== '-') {
    spl_autoload_register(static function (string $class) use ($kalySrc): void {
        if (str_starts_with($class, 'Kaly\\Di\\')) {
            $file = $kalySrc . '/src/' . substr($class, strlen('Kaly\\Di\\')) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    }, true, true);
}
$bootstrapMs = (hrtime(true) - $startedNs) / 1e6;

// Autoload activity accounting: the graph autoloader counts every include and
// its bytes, because class loading — not container logic — dominated the
// fresh-process lifecycle in C2.
$autoloadCount = 0;
$autoloadBytes = 0;
spl_autoload_register(static function (string $class) use ($graphDir, $namespace, &$autoloadCount, &$autoloadBytes): void {
    if (!str_starts_with($class, $namespace . '\\')) {
        return;
    }
    $short = substr($class, strlen($namespace) + 1);
    $file = $graphDir . '/' . str_replace('\\', '/', $short) . '.php';
    if (is_file($file)) {
        $autoloadCount++;
        $autoloadBytes += (int) filesize($file);
        require_once $file;
    }
});

$now = static fn(): float => hrtime(true) / 1e6;
$timed = static function (callable $fn) use ($now): array {
    $t0 = $now();
    $result = $fn();
    return ['ms' => $now() - $t0, 'result' => $result];
};

$assertions = (int) ini_get('zend.assertions');
$out = [
    'mode' => $mode,
    'bootstrapMs' => round($bootstrapMs, 4),
    'assertionsIni' => $assertions,
    'opcacheActive' => function_exists('opcache_get_status')
        && is_array(opcache_get_status(false))
        && (opcache_get_status(false)['opcache_enabled'] ?? false),
];

if ($mode !== 'ref') {
    $ctor = new ReflectionMethod(Definitions::class, '__construct');
    $supportsEager = $ctor->getNumberOfParameters() >= 1;
    $out['supportsEagerAssertions'] = $supportsEager;
    if ($mode === 'noeager' && !$supportsEager) {
        // Explicit support detection: an unsupported diagnostic-policy change
        // must surface, never silently degrade into the default policy.
        $out['unsupported'] = true;
        echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }
}

$countDistinct = static function (object $rootObject): int {
    $instances = [];
    $walk = static function (object $node) use (&$walk, &$instances): void {
        $id = spl_object_id($node);
        if (isset($instances[$id])) {
            return;
        }
        $instances[$id] = true;
        foreach (get_object_vars($node) as $value) {
            if (is_object($value)) {
                $walk($value);
            }
        }
    };
    $walk($rootObject);
    return count($instances);
};

/**
 * One complete lifecycle: definitions construction, container creation, first
 * resolution. Returns timings plus the container/root for reuse measurements.
 * The consumer code is byte-identical across library revisions.
 */
$runLifecycle = static function () use ($timed, $mode, $graphDir, $root, $namespace): array {
    if ($mode === 'ref') {
        // The C2 reference, unchanged: direct instantiation emitted by the
        // graph generator in dependency order, the way a compiled container
        // would emit it — no reflection at all.
        InstantiationRegistry::reset();
        $c = $timed(static function () use ($namespace): object {
            $compiled = $namespace . '\\Compiled';
            $instance = new $compiled();
            return $instance->build();
        });
        return [
            'definitionsMs' => 0.0,
            'buildMs' => 0.0,
            'resolutionMs' => round($c['ms'], 4),
            'container' => null,
            'root' => $c['result'],
        ];
    }

    $allServices = json_decode((string) file_get_contents($graphDir . '/services.json'), true);
    $eager = $mode === 'default';
    $defs = $timed(static function () use ($allServices, $eager): Definitions {
        $definitions = $eager ? new Definitions() : new Definitions(false);
        foreach ($allServices as $service) {
            $definitions->bind($service, $service);
        }
        return $definitions;
    });
    $b = $timed(static fn(): KalyContainer => new KalyContainer($defs['result']));
    $container = $b['result'];
    InstantiationRegistry::reset();
    $res = $timed(static fn(): object => $container->get($root));
    return [
        'definitionsMs' => round($defs['ms'], 4),
        'buildMs' => round($b['ms'], 4),
        'resolutionMs' => round($res['ms'], 4),
        'container' => $container,
        'root' => $res['result'],
    ];
};

// ---- first lifecycle: the fresh-process measurement ------------------------
// firstLifecycleMs is the boundary the report reasons about: definitions +
// container creation + first resolution, without bootstrap, identity proofs,
// repeated resolutions or the second pass. harnessTotalMs is the honest cost
// of the whole child process and is never presented as a request cost.
$memoryBefore = memory_get_usage();
$lifecycleStart = hrtime(true);
$first = $runLifecycle();
$firstLifecycleMs = (hrtime(true) - $lifecycleStart) / 1e6;
$rootObject = $first['root'];
$instantiations = InstantiationRegistry::count();
$distinct = $countDistinct($rootObject);

$out['definitionsMs'] = $first['definitionsMs'];
$out['buildMs'] = $first['buildMs'];
$out['resolutionMs'] = $first['resolutionMs'];
$out['firstLifecycleMs'] = round($firstLifecycleMs, 4);

// Repeated resolution: warm gets against the same container, median of 10.
if ($first['container'] !== null) {
    $container = $first['container'];
    $reuses = [];
    for ($k = 0; $k < 10; $k++) {
        $reuses[] = $timed(static fn(): object => $container->get($root))['ms'];
    }
    sort($reuses);
    $out['reuseMs'] = round($reuses[5], 5);
    $out['reuseSameInstance'] = $container->get($root) === $rootObject;
    $out['reuseNewInstantiations'] = InstantiationRegistry::count() - $instantiations;
} else {
    $out['reuseMs'] = 0.0;
    $out['reuseSameInstance'] = true;
    $out['reuseNewInstantiations'] = 0;
}

// ---- second lifecycle in the same process: the reused-process dimension ----
// Everything the process retains (loaded classes, reflection caches, static
// state) carries over. This models a long-lived application worker or a test
// suite rebuilding its resources — not PHP-FPM, which does not preserve
// objects or applicative static caches between requests.
unset($first, $rootObject, $container);
// Both lifecycles are measured with the same encompassing timer — summing
// individual phases for one and wall-timing the other would make the two
// numbers non-comparable.
$secondStart = hrtime(true);
$second = $runLifecycle();
$out['secondLifecycleMs'] = round((hrtime(true) - $secondStart) / 1e6, 4);
$out['secondLifecycleResolutionMs'] = $second['resolutionMs'];

$out['instantiations'] = $instantiations;
$out['distinctInstances'] = $distinct;
$out['autoloadCount'] = $autoloadCount;
$out['autoloadBytes'] = $autoloadBytes;
$out['memoryPeakBytes'] = memory_get_peak_usage();
// End-of-cycle footprint: the second container may still be live here — the
// process footprint at end of cycle, not one lifecycle's retained memory.
$out['memoryEndOfCycleBytes'] = memory_get_usage() - $memoryBefore;

$cpuEnd = getrusage();
$out['cpuUserMs'] = round(($cpuEnd['ru_utime.tv_sec'] - $cpu0['ru_utime.tv_sec']) * 1000 + ($cpuEnd['ru_utime.tv_usec'] - $cpu0['ru_utime.tv_usec']) / 1000, 3);
$out['cpuSysMs'] = round(($cpuEnd['ru_stime.tv_sec'] - $cpu0['ru_stime.tv_sec']) * 1000 + ($cpuEnd['ru_stime.tv_usec'] - $cpu0['ru_stime.tv_usec']) / 1000, 3);
$out['harnessTotalMs'] = round((hrtime(true) - $startedNs) / 1e6, 4);

echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
