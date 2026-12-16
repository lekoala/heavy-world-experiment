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

$options = getopt('', ['sections::', 'renders::', 'cycles::', 'out::', 'environments::']);
$environments = explode(',', $options['environments'] ?? 'local');
$sectionList = array_map('intval', explode(',', $options['sections'] ?? '5,20,50'));
$renderList = array_map('intval', explode(',', $options['renders'] ?? '1,2,3,5,10'));
$cycles = (int) ($options['cycles'] ?? 3);
$out = $options['out'] ?? $root . '/benchmarks/results/template-cost.json';

$variants = ['t0native', 't0bnativedirect', 't0cfunctions', 't1kalytpl', 't2twigCold', 't3twigWarm'];
$baseTmp = sys_get_temp_dir() . '/tplcost-' . substr(md5((string) mt_rand()), 0, 6);
mkdir($baseTmp, 0777, true);

// W0 structural is the engine-intrinsic matrix; W1 presentation adds real
// per-item data treatment (money formatting, date formatting) at the
// repetition-heavy end, so the report can measure when the engine cost
// stops dominating the total — the boundary the C5 fragment-cache
// experiment will cross.
$workloads = [
    'structural' => ['sections' => $sectionList, 'renders' => $renderList],
    'presentation' => ['sections' => array_values(array_filter($sectionList, static fn(int $v): bool => $v >= 20)), 'renders' => [1, 10]],
];

$cells = [];
foreach ($environments as $environment) {
foreach ($workloads as $workload => $dims) {
  foreach ($dims['sections'] as $sections) {
    $fixture = TemplateFixtures::generate($baseTmp, $sections, $workload);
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

    foreach ($dims['renders'] as $rendersPerRequest) {

        $cell = [
            'environment' => $environment,
            'workload' => $workload,
            'sections' => $sections,
            'rendersPerRequest' => $rendersPerRequest,
            'distinctTemplates' => $sections + 2, // sections + item + layout/page pair counted once
            'compilation' => $compilation,
            'variants' => [],
        ];

        foreach ($variants as $variant) {
            $runs = [];
            for ($cycle = 0; $cycle < $cycles; $cycle++) {
                if ($environment === 'docker-opcache') {
                    $cmd = [
                        'docker', 'run', '--rm', '--user', (string) posix_getuid() . ':' . (string) posix_getgid(),
                        '-v', $root . ':' . $root,
                        '-v', $baseTmp . ':' . $baseTmp,
                        '-v', sys_get_temp_dir() . ':' . sys_get_temp_dir(),
                        '-w', $root,
                        'php:8.4-cli',
                        'php', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable',
                        $root . '/bin/template-render-cycle.php', $variant, $fixtureDir, (string) $sections, (string) $rendersPerRequest, $twigCache,
                    ];
                } else {
                    $cmd = array_merge(
                        [PHP_BINARY, $root . '/bin/template-render-cycle.php', $variant, $fixtureDir, (string) $sections, (string) $rendersPerRequest, $twigCache],
                    );
                }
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
                'totalCycleMs' => $median('totalCycleMs'),
                'renderHashes' => $runs[0]['renderHashes'],
                'hashesDistinctPerRender' => $runs[0]['hashesDistinctPerRender'],
                'outputBytes' => $runs[0]['outputBytes'],
                'itemCount' => $runs[0]['itemCount'],
                'includesPerRender' => $runs[0]['includesPerRender'],
                'buffersPerRender' => $runs[0]['buffersPerRender'],
                'callsPerRender' => $runs[0]['callsPerRender'],
                'opcacheActive' => $runs[0]['opcacheActive'],
                'memoryPeakBytes' => $median('memoryPeakBytes'),
                'cpuUserMs' => $median('cpuUserMs'),
                'cpuSysMs' => $median('cpuSysMs'),
                'coldCompiledBytes' => $variant === 't2twigCold' ? $runs[0]['compiledBytes'] : 0,
            ];
        }

        // Cross-engine semantic equivalence verified for EVERY render with
        // varying data: for each render index, all variants must produce the
        // same canonical output. A cache serving stale output from a previous
        // render cannot pass, because data changes per render.
        $perRenderEquivalent = true;
        for ($r = 0; $r < $rendersPerRequest; $r++) {
            $atR = array_unique(array_map(static fn(array $v): string => $v['renderHashes'][$r] ?? 'missing', $cell['variants']));
            if (count($atR) !== 1) {
                $perRenderEquivalent = false;
            }
        }
        $expectedItems = $sections * TemplateFixtures::ITEMS_PER_SECTION;
        $cell['outputEquivalent'] = $perRenderEquivalent;
        $cell['itemCountCorrect'] = $cell['variants']['t0native']['itemCount'] === $expectedItems;
        $cells[] = $cell;
        echo "cell $environment-$workload-s$sections-r$rendersPerRequest done\n";
    }
  }
}
}

// Invalidation probe: a compiled artifact must render the correct version of
// the template, not only render fast. Mutating a source template must be
// invisible to a warm production cache (stale by contract) and visible after
// recompilation; file-based engines must track the source immediately.
$invDir = $baseTmp . '/inv';
$invFixture = TemplateFixtures::generate($invDir, 2);
$invData = TemplateFixtures::buildData(2, 0);
$invCanonic = static function (string $output): string {
    return md5(str_replace(['&apos;', '&#039;'], "'", trim((string) preg_replace(['/>\s+</', '/\s+/'], ['><', ' '], $output))));
};
$invResults = [];

// Twig warm cache (production mode: auto_reload off)
$invCache = $invFixture['dir'] . '/twig-cache';
mkdir($invCache, 0777, true);
$invTwig = new Environment(new FilesystemLoader($invFixture['dir'] . '/twig'), ['cache' => $invCache, 'auto_reload' => false, 'autoescape' => 'html']);
$before = $invTwig->render('page.twig', $invData);
$hashBefore = $invCanonic($before);
// mutate the item template
$itemPath = $invFixture['dir'] . '/twig/item.twig';
file_put_contents($itemPath, '<li><span>{{ item.name }}</span><b>{{ item.price }}</b><i>{{ item.note }}</i><u>mutated</u></li>');
$afterMutation = $invTwig->render('page.twig', $invData);
$staleInWarmCache = $invCanonic($afterMutation) === $hashBefore;
// recompile into a fresh cache, then render in a FRESH process: inside this
// parent process the compiled class names are already loaded and a recompile
// would silently reuse the old classes — exactly the trap the measurement
// must not fall into.
$invCache2 = $invFixture['dir'] . '/twig-cache-2';
mkdir($invCache2, 0777, true);
$compileCmd = implode(' ', array_map('escapeshellarg', [
    PHP_BINARY, __FILE__, '--compile-child', $invFixture['dir'], '2', $invCache2,
]));
exec($compileCmd . ' 2>/dev/null');
// Simpler and robust: a tiny dedicated child file.
$childFile = $baseTmp . '/render-child.php';
file_put_contents($childFile, '<?php require ' . var_export($root . '/vendor/autoload.php', true) . ';
use HeavyWorld\TplCost\TemplateFixtures;
$twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader($argv[1]), [\'cache\' => $argv[2], \'auto_reload\' => false, \'autoescape\' => \'html\']);
echo $twig->render(\'page.twig\', TemplateFixtures::buildData(2, 0));
');
$renderCmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $childFile, $invFixture['dir'] . '/twig', $invCache2]));
$afterRecompile = (string) shell_exec($renderCmd . ' 2>/dev/null');
$correctAfterRecompile = $invCanonic($afterRecompile) !== $hashBefore && str_contains($afterRecompile, '<u>mutated</u>');
$invResults['twigWarmCache'] = [
    'staleAfterMutationWithoutRebuild' => $staleInWarmCache,
    'correctAfterRecompile' => $correctAfterRecompile,
];

// File-based engines: restore item template mutation semantics in kaly/native dialects
foreach (['kaly' => 'item.phtml', 'native' => 'item.php'] as $dialect => $itemFile) {
    $dialectDir = $invFixture['dir'] . '/' . $dialect;
    $original = (string) file_get_contents($dialectDir . '/' . $itemFile);
    $renderDialect = static function () use ($dialect, $dialectDir, $invData): string {
        if ($dialect === 'kaly') {
            return (string) (new \Kaly\Tpl\ViewEngine($dialectDir))->render('page', $invData);
        }
        ob_start();
        extract($invData, EXTR_SKIP);
        require $dialectDir . '/page.php';
        return (string) ob_get_clean();
    };
    $hashBeforeD = $invCanonic($renderDialect());
    // equivalent mutation: append the same visible marker
    if ($dialect === 'kaly') {
        file_put_contents($dialectDir . '/' . $itemFile, str_replace('</li>', '<u>mutated</u></li>', $original));
    } else {
        file_put_contents($dialectDir . '/' . $itemFile, str_replace('</li>', '<u>mutated</u></li>', $original));
    }
    $afterD = $renderDialect();
    $invResults[$dialect] = [
        'correctImmediatelyAfterMutation' => $invCanonic($afterD) !== $hashBeforeD && str_contains($afterD, '<u>mutated</u>'),
    ];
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
    'opcacheNote' => 'opcacheActive is the effective state detected inside each measured child process',
    'invalidation' => $invResults,
    'cells' => $cells,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'wrote ' . $out . "\n";
