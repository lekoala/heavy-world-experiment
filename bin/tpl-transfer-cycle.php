<?php

declare(strict_types=1);

use HeavyWorld\TplTransfer\TransferFixtures;
use Kaly\Tpl\ViewEngine;

/**
 * Phase IV iteration 2 — one fresh-process template-rendering cycle against a
 * selectable kaly-tpl source tree. Same methodology as the C2 replay:
 * byte-identical consumer templates across revisions, the engine source tree
 * is the only difference.
 *
 * Usage:
 *   php tpl-transfer-cycle.php <structure> <tplSrcDir> <fixtureDir> <sections> <renders> <workload>
 *
 * structure: item | list | inline — the granularity ladder, fixtures generated
 * by TransferFixtures. renders: number of warm renders after the first, each
 * with varying data so nothing cacheable passes silently.
 *
 * Correctness verification is excluded from timed sections: per-render output
 * hashes are computed after timing and reported for the parent to compare.
 * Prints one JSON object on stdout.
 */

$startedNs = hrtime(true);
$cpu0 = getrusage();

[, $structure, $tplSrc, $fixtureDir, $sectionsArg, $rendersArg, $workload] = array_pad($argv, 7, null);
$sections = (int) $sectionsArg;
$renders = (int) $rendersArg;
if (!$structure || !$tplSrc || !$fixtureDir || $sections < 1 || $renders < 1) {
    fwrite(
        STDERR,
        "usage: tpl-transfer-cycle.php <structure> <tplSrcDir> <fixtureDir> <sections> <renders> <workload>\n",
    );
    exit(2);
}

require dirname(__DIR__) . '/vendor/autoload.php';

// Kaly\Tpl resolves from the selected pinned source tree BEFORE vendor's
// copy — registered after the Composer autoloader with prepend so it wins.
if ($tplSrc !== '-') {
    spl_autoload_register(
        static function (string $class) use ($tplSrc): void {
            if (str_starts_with($class, 'Kaly\\Tpl\\')) {
                $file = $tplSrc . '/src/' . substr($class, strlen('Kaly\\Tpl\\')) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        },
        true,
        true,
    );
}
$bootstrapMs = (hrtime(true) - $startedNs) / 1e6;

$now = static fn(): float => hrtime(true) / 1e6;

// ---- engine initialization, timed separately -------------------------------
$initStart = hrtime(true);
$engine = new ViewEngine($fixtureDir . '/' . $structure);
$initMs = (hrtime(true) - $initStart) / 1e6;

$render = static function (array $data) use ($engine): string {
    return (string) $engine->render('page', $data);
};

// ---- fixture data preparation, timed separately from rendering -------------
// buildData() is application-side data construction, not template work: the
// render timings below are pure engine rendering, and the combined lifecycle
// keeps both so the two are never conflated.
$prepStart = hrtime(true);
$datasets = [TransferFixtures::buildData($sections, 0)];
for ($r = 1; $r <= $renders; $r++) {
    $datasets[] = TransferFixtures::buildData($sections, $r);
}
$dataPrepMs = (hrtime(true) - $prepStart) / 1e6;

// ---- first render (cold: template loading, path resolution, scopes) --------
$firstStart = hrtime(true);
$firstOutput = $render($datasets[0]);
$firstRenderMs = (hrtime(true) - $firstStart) / 1e6;

// ---- warm renders: pure rendering, varying data -----------------------------
// Correctness hashing is excluded from every timed section: outputs are kept
// raw and hashed only after the timing loop ends.
$warmTimes = [];
$warmTotalMs = 0.0;
$rawOutputs = [$firstOutput];
for ($r = 1; $r <= $renders; $r++) {
    $t0 = hrtime(true);
    $rawOutputs[] = $render($datasets[$r]);
    $dt = (hrtime(true) - $t0) / 1e6;
    $warmTimes[] = $dt;
    $warmTotalMs += $dt;
}

// correctness verification happens here — outside all render/lifecycle timing
$hashStart = hrtime(true);
$outputs = array_map('sha1', $rawOutputs);
unset($rawOutputs);
$hashingMs = (hrtime(true) - $hashStart) / 1e6;

sort($warmTimes);
$warmMedianMs = $warmTimes[intdiv(count($warmTimes), 2)] ?? 0.0;

// pure render lifecycle: engine + rendering only. lifecycleMs stays the
// combined measurement — everything a render-driven request actually spends.
$pureRenderLifecycleMs = $initMs + $firstRenderMs + $warmTotalMs;
$lifecycleMs = $pureRenderLifecycleMs + $dataPrepMs;
$memoryPeak = memory_get_peak_usage();
$memoryEnd = memory_get_usage();

$cpuEnd = getrusage();
$out = [
    'structure' => $structure,
    'bootstrapMs' => round($bootstrapMs, 4),
    'engineInitMs' => round($initMs, 4),
    'dataPrepMs' => round($dataPrepMs, 4),
    'firstRenderMs' => round($firstRenderMs, 4),
    'warmRenderMedianMs' => round($warmMedianMs, 4),
    'warmRendersTotalMs' => round($warmTotalMs, 4),
    'pureRenderLifecycleMs' => round($pureRenderLifecycleMs, 4),
    'lifecycleMs' => round($lifecycleMs, 4),
    'correctnessHashingMs' => round($hashingMs, 4),
    'memoryPeakBytes' => $memoryPeak,
    'memoryEndOfCycleBytes' => $memoryEnd,
    'cpuUserMs' => round(
        (($cpuEnd['ru_utime.tv_sec'] - $cpu0['ru_utime.tv_sec']) * 1000)
        + (($cpuEnd['ru_utime.tv_usec'] - $cpu0['ru_utime.tv_usec']) / 1000),
        3,
    ),
    'cpuSysMs' => round(
        (($cpuEnd['ru_stime.tv_sec'] - $cpu0['ru_stime.tv_sec']) * 1000)
        + (($cpuEnd['ru_stime.tv_usec'] - $cpu0['ru_stime.tv_usec']) / 1000),
        3,
    ),
    'opcacheActive' =>
        function_exists('opcache_get_status')
            && is_array(opcache_get_status(false))
            && (opcache_get_status(false)['opcache_enabled'] ?? false),
    'phpVersion' => PHP_VERSION,
    'zendVersion' => zend_version(),
    'opcacheConfig' => (static function (): array {
        if (!function_exists('opcache_get_configuration')) {
            return [];
        }
        $config = opcache_get_configuration();
        $directives = is_array($config) && isset($config['directives']) && is_array($config['directives'])
            ? $config['directives']
            : [];
        $keys = [
            'opcache.enable',
            'opcache.enable_cli',
            'opcache.memory_consumption',
            'opcache.interned_strings_buffer',
            'opcache.max_accelerated_files',
            'opcache.validate_timestamps',
            'opcache.jit',
        ];
        $out = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $directives)) {
                $out[$key] = $directives[$key];
            }
        }
        return $out;
    })(),
    'outputHashes' => $outputs,
    'outputLength' => strlen($firstOutput),
    'harnessTotalMs' => round((hrtime(true) - $startedNs) / 1e6, 4),
];

echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
