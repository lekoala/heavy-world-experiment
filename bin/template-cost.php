<?php

declare(strict_types=1);

/**
 * Parent orchestrator for template-cost (C3). Generates the tri-dialect
 * fixtures, pre-compiles the Twig cache once per cell (timed as upfront cost),
 * spawns fresh PHP processes per variant and aggregates the per-request
 * lifecycle measurements. Compares output hashes across engines: rendering
 * correctness is semantic output equivalence, not per-engine success.
 *
 * Usage: php bin/template-cost.php [--sections=5,20,50] [--renders=1,10] [--cycles=3] [--out=path]
 */

use HeavyWorld\TplCost\TemplateFixtures;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

// Compile child mode: compiling in a fresh process measures the real work —
// inside the parent process the compiled classes stay loaded and later
// compiles would be silently skipped.
if (($argv[1] ?? null) === '--compile-child') {
    [, , $compileFixture, $compileSections, $compileCache] = $argv;
    mkdir($compileCache, 0777, true);
    $compileStart = hrtime(true);
    $compileTwig = new Environment(new FilesystemLoader($compileFixture . '/twig'), [
        'cache' => $compileCache,
        'auto_reload' => false,
    ]);
    $compileTwig->load('page.twig');
    for ($ci = 1; $ci <= (int) $compileSections; $ci++) {
        $compileTwig->load('section_' . $ci . '.twig');
    }
    $compileTwig->load('item.twig');
    $compileMsChild = (hrtime(true) - $compileStart) / 1e6;
    $compileBytes = 0;
    foreach (glob($compileCache . '/*/*.php') ?: [] as $cf) {
        $compileBytes += (int) filesize($cf);
    }
    echo json_encode(['upfrontMs' => round($compileMsChild, 3), 'bytes' => $compileBytes]) . "\n";
    exit(0);
}

$options = getopt('', ['sections::', 'renders::', 'cycles::', 'out::']);
$sectionList = array_map('intval', explode(',', $options['sections'] ?? '5,20,50'));
$renderList = array_map('intval', explode(',', $options['renders'] ?? '1,10'));
$cycles = (int) ($options['cycles'] ?? 3);
$out = $options['out'] ?? $root . '/benchmarks/results/template-cost.json';

$variants = ['t0native', 't1kalytpl', 't2twigCold', 't3twigWarm'];
$baseTmp = sys_get_temp_dir() . '/tplcost-' . substr(md5((string) mt_rand()), 0, 6);
mkdir($baseTmp, 0777, true);

$cells = [];
foreach ($sectionList as $sections) {
    $fixture = TemplateFixtures::generate($baseTmp, $sections);
    $fixtureDir = $fixture['dir'];

    // Compile once per section size in a fresh child process: this is the
    // deployment-time cost the warm variant amortizes per request.
    $twigCache = $fixtureDir . '/twig-cache';
    $compileCmd = implode(' ', array_map('escapeshellarg', [
        PHP_BINARY, __FILE__, '--compile-child', $fixtureDir, (string) $sections, $twigCache,
    ]));
    $compileOut = [];
    exec($compileCmd . ' 2>/dev/null', $compileOut, $compileCode);
    if ($compileCode !== 0 || $compileOut === []) {
        throw new RuntimeException("compile child failed for s$sections");
    }
    $compilation = json_decode(end($compileOut), true, 512, JSON_THROW_ON_ERROR);

    foreach ($renderList as $rendersPerRequest) {

        $cell = [
            'sections' => $sections,
            'rendersPerRequest' => $rendersPerRequest,
            'distinctTemplates' => $sections + 2, // sections + item + layout/page pair counted once
            'compilation' => $compilation,
            'variants' => [],
        ];

        foreach ($variants as $variant) {
            $runs = [];
            for ($cycle = 0; $cycle < $cycles; $cycle++) {
                $cmd = array_merge(
                    [PHP_BINARY, $root . '/bin/template-render-cycle.php', $variant, $fixtureDir, (string) $sections, (string) $rendersPerRequest, $twigCache],
                );
                $command = implode(' ', array_map('escapeshellarg', $cmd));
                $output = [];
                $code = 0;
                exec($command . ' 2>/dev/null', $output, $code);
                if ($code !== 0 || $output === []) {
                    throw new RuntimeException("child failed: $variant s$sections r$rendersPerRequest cycle$cycle (code $code)");
                }
                $runs[] = json_decode(end($output), true, 512, JSON_THROW_ON_ERROR);
            }
            $median = static function (string $key) use ($runs): float {
                $values = array_map(static fn(array $r): float => (float) ($r[$key] ?? 0), $runs);
                sort($values);
                return round($values[intdiv(count($values), 2)], 4);
            };
            $cell['variants'][$variant] = [
                'bootstrapMs' => $median('bootstrapMs'),
                'setupMs' => $median('setupMs'),
                'firstRenderMs' => $median('firstRenderMs'),
                'warmMedianMs' => $median('warmMedianMs'),
                'outputHash' => $runs[0]['outputHash'],
                'outputBytes' => $runs[0]['outputBytes'],
                'itemCount' => $runs[0]['itemCount'],
                'memoryPeakBytes' => $median('memoryPeakBytes'),
                'cpuUserMs' => $median('cpuUserMs'),
                'cpuSysMs' => $median('cpuSysMs'),
                'coldCompiledBytes' => $variant === 't2twigCold' ? $runs[0]['compiledBytes'] : 0,
            ];
        }

        // Cross-engine semantic equivalence: every variant must produce the
        // same canonical output and the full item count.
        $hashes = array_unique(array_map(static fn(array $v): string => $v['outputHash'], $cell['variants']));
        $expectedItems = $sections * TemplateFixtures::ITEMS_PER_SECTION;
        $cell['outputEquivalent'] = count($hashes) === 1;
        $cell['itemCountCorrect'] = $cell['variants']['t0native']['itemCount'] === $expectedItems;
        $cells[] = $cell;
        echo "cell s$sections-r$rendersPerRequest done\n";
    }
}

$composer = json_decode((string) file_get_contents($root . '/composer.lock'), true);
$versions = [];
foreach ($composer['packages-dev'] ?? [] as $pkg) {
    if (in_array($pkg['name'], ['lekoala/kaly-tpl', 'twig/twig'], true)) {
        $versions[$pkg['name']] = $pkg['version'];
    }
}

$artifact = [
    'suite' => 'template-cost',
    'php' => PHP_VERSION,
    'opcache' => false,
    'versions' => $versions,
    'cycles' => $cycles,
    'cells' => $cells,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'wrote ' . $out . "\n";
