<?php

declare(strict_types=1);

/**
 * Fresh-process rendering cycle child for template-cost. Measures the complete
 * per-request lifecycle of one template-engine variant: bootstrap, engine
 * setup, first render (cold: class/template loading) and repeated warm
 * renders, then reports memory, CPU and an output hash for cross-engine
 * equivalence verification.
 *
 * Usage: php template-render-cycle.php <variant> <fixtureDir> <sections> <renders> [twigCacheDir]
 */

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
$data = TemplateFixtures::buildData($sections);
$now = static fn(): float => hrtime(true) / 1e6;

$setupMs = 0.0;
$renderOnce = null;

switch ($variant) {
    case 't0native':
        $pageFile = $fixtureDir . '/native/page.php';
        $renderOnce = static function () use ($pageFile, $data): string {
            ob_start();
            extract($data, EXTR_SKIP);
            require $pageFile;
            return (string) ob_get_clean();
        };
        break;

    case 't1kalytpl':
        $t0 = $now();
        $engine = new ViewEngine($fixtureDir . '/kaly');
        $setupMs = $now() - $t0;
        $renderOnce = static fn(): string => (string) $engine->render('page', $data);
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
            mkdir($cache, 0777, true);
        }
        $t0 = $now();
        $twig = new Environment(new FilesystemLoader($fixtureDir . '/twig'), [
            'cache' => $cache,
            'auto_reload' => false,
            'autoescape' => 'html',
        ]);
        $setupMs = $now() - $t0;
        $renderOnce = static fn(): string => $twig->render('page.twig', $data);
        break;

    default:
        fwrite(STDERR, "unknown variant: $variant\n");
        exit(2);
}

$firstStart = $now();
$output = $renderOnce();
$firstRenderMs = $now() - $firstStart;
// Escaping output is not byte-portable across engines: kaly-tpl emits the
// XML-style &apos; where htmlspecialchars() emits &#039;. Both are correct
// HTML entities for the same character — canonicalize before comparison.
$canonical = str_replace(['&apos;', '&#039;'], "'", (string) preg_replace('/\s+/', ' ', $output));
$outputHash = md5($canonical);
$outputBytes = strlen($output);
$itemCount = substr_count($output, '<li>');

$warmTimes = [];
for ($r = 1; $r < $renders; $r++) {
    $start = $now();
    $renderOnce();
    $warmTimes[] = $now() - $start;
}
sort($warmTimes);
$warmMedianMs = $warmTimes === [] ? 0.0 : $warmTimes[intdiv(count($warmTimes), 2)];

if ($variant === 't2twigCold' && isset($cache) && is_string($cache)) {
    $compiledBytes = 0;
    foreach (glob($cache . '/*/*.php') ?: [] as $f) {
        $compiledBytes += (int) filesize($f);
    }
} else {
    $compiledBytes = 0;
}

$usage = getrusage();
echo json_encode([
    'variant' => $variant,
    'bootstrapMs' => round($bootstrapMs, 4),
    'setupMs' => round($setupMs, 4),
    'firstRenderMs' => round($firstRenderMs, 4),
    'warmMedianMs' => round($warmMedianMs, 4),
    'renders' => $renders,
    'outputHash' => $outputHash,
    'outputBytes' => $outputBytes,
    'itemCount' => $itemCount,
    'compiledBytes' => $compiledBytes,
    'memoryPeakBytes' => memory_get_peak_usage(true),
    'cpuUserMs' => $usage['ru_utime.tv_sec'] * 1000 + intdiv($usage['ru_utime.tv_usec'], 1000),
    'cpuSysMs' => $usage['ru_stime.tv_sec'] * 1000 + intdiv($usage['ru_stime.tv_usec'], 1000),
], JSON_THROW_ON_ERROR) . "\n";
