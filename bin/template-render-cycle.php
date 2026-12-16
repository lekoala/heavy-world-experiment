<?php

declare(strict_types=1);

/**
 * Fresh-process rendering cycle child for template-cost. Measures the complete
 * per-request lifecycle of one template-engine variant: bootstrap, engine
 * setup, first render (cold: class/template loading) and repeated warm
 * renders — each with distinct data so a stale cache cannot pass — then
 * reports memory, CPU, mechanism counts (includes/buffers/calls instrumented
 * in the generated fixtures), the real total cycle time, the effective OPcache
 * state and per-render output hashes for cross-engine equivalence checks.
 *
 * Usage: php template-render-cycle.php <variant> <fixtureDir> <sections> <renders> [twigCacheDir]
 */

use HeavyWorld\TplCost\IncludeCounter;
use HeavyWorld\TplCost\TemplateFixtures;
use Kaly\Tpl\ViewEngine;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

$root = dirname(__DIR__);
$bootStart = hrtime(true);
require $root . '/vendor/autoload.php';
$bootstrapMs = (hrtime(true) - $bootStart) / 1e6;

[, $variant, $fixtureDir, $sectionsArg, $rendersArg] = $argv;
$sections = (int) $sectionsArg;
$renders = (int) $rendersArg;
$twigCacheDir = $argv[5] ?? null;
$now = static fn(): float => hrtime(true) / 1e6;

$setupMs = 0.0;
$renderOnce = null;

switch ($variant) {
    case 't0native':
        $pageFile = $fixtureDir . '/native/page.php';
        $renderOnce = static function (array $data) use ($pageFile): string {
            ob_start();
            extract($data, EXTR_SKIP);
            require $pageFile;
            return (string) ob_get_clean();
        };
        break;

    case 't0bnativedirect':
        $pageFile = $fixtureDir . '/nativedirect/page.php';
        $renderOnce = static function (array $data) use ($pageFile): string {
            ob_start();
            extract($data, EXTR_SKIP);
            require $pageFile;
            return (string) ob_get_clean();
        };
        break;

    case 't0cfunctions':
        // Render functions load once per process — the manual equivalent of a
        // compiled template. Loading cost is part of setup, not of renders.
        $t0 = $now();
        require $fixtureDir . '/functions/renderers.php';
        $setupMs = $now() - $t0;
        $renderOnce = static fn(array $data): string => renderPageT($data);
        break;

    case 't1kalytpl':
        $t0 = $now();
        $engine = new ViewEngine($fixtureDir . '/kaly');
        $setupMs = $now() - $t0;
        $renderOnce = static fn(array $data): string => (string) $engine->render('page', $data);
        break;

    case 't2twigCold':
    case 't3twigWarm':
        // Cold: a private empty cache dir per process — compilation happens
        // inside the measured request, as on a cache miss or fresh deploy.
        // Warm: a shared pre-compiled cache — the steady state per request.
        $cache = $variant === 't2twigCold'
            ? sys_get_temp_dir() . '/twigcold-' . getmypid() . '-' . $sections
            : $twigCacheDir;
        if ($variant === 't2twigCold') {
            if (!is_dir($cache)) {
                mkdir($cache, 0777, true);
            }
        }
        $t0 = $now();
        $twig = new Environment(new FilesystemLoader($fixtureDir . '/twig'), [
            'cache' => $cache,
            'auto_reload' => false,
            'autoescape' => 'html',
        ]);
        $setupMs = $now() - $t0;
        $renderOnce = static fn(array $data): string => $twig->render('page.twig', $data);
        break;

    default:
        fwrite(STDERR, "unknown variant: $variant\n");
        exit(2);
}

$canon = static function (string $output): string {
    // Escaping output is not byte-portable across engines: kaly-tpl emits the
    // XML-style &apos; where htmlspecialchars() emits &#039;. Both are correct
    // HTML entities for the same character — canonicalize before comparison.
    return str_replace(
        ['&apos;', '&#039;'],
        "'",
        trim((string) preg_replace(['/>\s+</', '/\s+/'], ['><', ' '], $output))
    );
};

$totalStart = $now();
$firstStart = $now();
$data = TemplateFixtures::buildData($sections, 0);
IncludeCounter::reset();
$output = $renderOnce($data);
$firstRenderMs = $now() - $firstStart;
$firstRenderIncludes = IncludeCounter::$includes;
$firstRenderBuffers = IncludeCounter::$buffers;
$firstRenderCalls = IncludeCounter::$calls;
$renderHashes = [md5($canon($output))];
$outputBytes = strlen($output);
$itemCount = substr_count($output, '<li>');

$warmTimes = [];
for ($r = 1; $r < $renders; $r++) {
    $renderData = TemplateFixtures::buildData($sections, $r);
    $start = $now();
    $renderOutput = $renderOnce($renderData);
    $warmTimes[] = $now() - $start;
    $renderHashes[] = md5($canon($renderOutput));
}
$totalMs = $now() - $totalStart;
sort($warmTimes);
$warmMedianMs = $warmTimes === [] ? 0.0 : $warmTimes[intdiv(count($warmTimes), 2)];

// Distinct data per render must produce distinct outputs: identical hashes
// across renders would mean the variation is ineffective.
$hashesDistinct = count(array_unique($renderHashes)) === count($renderHashes);

$compiledBytes = 0;
if ($variant === 't2twigCold' && isset($cache) && is_string($cache) && is_dir($cache)) {
    foreach (glob($cache . '/*/*.php') ?: [] as $f) {
        $compiledBytes += (int) filesize($f);
    }
}

$opcacheActive = extension_loaded('Zend OPcache')
    && function_exists('opcache_get_status')
    && (opcache_get_status(false)['opcache_enabled'] ?? false);

$usage = getrusage();
echo json_encode([
    'variant' => $variant,
    'bootstrapMs' => round($bootstrapMs, 4),
    'setupMs' => round($setupMs, 4),
    'firstRenderMs' => round($firstRenderMs, 4),
    'warmMedianMs' => round($warmMedianMs, 4),
    'totalCycleMs' => round($totalMs + $bootstrapMs + $setupMs, 4),
    'renders' => $renders,
    'renderHashes' => $renderHashes,
    'hashesDistinctPerRender' => $hashesDistinct,
    'outputBytes' => $outputBytes,
    'itemCount' => $itemCount,
    'compiledBytes' => $compiledBytes,
    'includesPerRender' => $firstRenderIncludes,
    'buffersPerRender' => $firstRenderBuffers,
    'callsPerRender' => $firstRenderCalls,
    'opcacheActive' => $opcacheActive,
    'memoryPeakBytes' => memory_get_peak_usage(true),
    'cpuUserMs' => $usage['ru_utime.tv_sec'] * 1000 + intdiv($usage['ru_utime.tv_usec'], 1000),
    'cpuSysMs' => $usage['ru_stime.tv_sec'] * 1000 + intdiv($usage['ru_stime.tv_usec'], 1000),
], JSON_THROW_ON_ERROR) . "\n";
