<?php

declare(strict_types=1);

use HeavyWorld\TplTransfer\TransferFixtures;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Phase IV iteration 2 — zendtop profiling of a representative subset of the
 * kaly-tpl optimization-transfer matrix. Profiles explain the unprofiled
 * measurements in tpl-transfer-cost.json; they never replace them. Profiler
 * overhead is measured separately against the identical unprofiled child in
 * the same container.
 *
 * Representative subset: sections 20, structural workload, OPcache off — raw
 * work attribution. Call counts are structural; no claim is made that the
 * time or allocation distribution is identical with OPcache enabled.
 *
 * Functions are classified by responsibility, not merely by name: template
 * inclusion, output buffering, variable validation, path resolution, context
 * construction, escaping — the categories of the brief mapped onto the
 * library classes that own them.
 */

$options = getopt('', ['out::', 'zendtop::', 'sections::', 'opcache::', 'variants::']);
$outDir = (string) ($options['out'] ?? 'benchmarks/results/tpl-transfer-profiles');
if (!str_starts_with($outDir, '/')) {
    $outDir = dirname(__DIR__) . '/' . $outDir;
}
$zendtopDir = (string) ($options['zendtop'] ?? '/tmp/zendtop-build/zendtop');
$sections = (int) ($options['sections'] ?? 20);
$opcache = filter_var($options['opcache'] ?? false, FILTER_VALIDATE_BOOL);
$root = dirname(__DIR__);

if (!is_file($zendtopDir . '/ext/modules/zendtop.so')) {
    throw new RuntimeException("zendtop extension not built at $zendtopDir — see experiments/tpl-transfer/README.md");
}
if (!is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

$fixture = TransferFixtures::generate(sys_get_temp_dir(), $sections, 'structural');
$fixtureDir = $fixture['dir'];

$sources = [
    '070' => $root . '/experiments/tpl-transfer/sources/070',
    '080' => $root . '/experiments/tpl-transfer/sources/080',
];
$variants = [
    'item070' => ['item', '070'],
    'item080' => ['item', '080'],
    'list070' => ['list', '070'],
    'list080' => ['list', '080'],
    'inline080' => ['inline', '080'],
];
if (isset($options['variants'])) {
    $selected = array_filter(array_map('trim', explode(',', (string) $options['variants'])));
    $variants = array_intersect_key($variants, array_flip($selected));
    if ($variants === []) {
        throw new RuntimeException('no known variant selected');
    }
}

$opcacheIni = $opcache
    ? ['-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable']
    : ['-d', 'opcache.enable_cli=0'];

$dockerBase = [
    'docker',
    'run',
    '--rm',
    '--user',
    (string) posix_getuid() . ':' . (string) posix_getgid(),
    '-v',
    $root . ':' . $root,
    '-v',
    '/tmp:/tmp',
    '-v',
    $zendtopDir . ':' . $zendtopDir,
    '-w',
    $zendtopDir,
    'php:8.4-cli',
];

$childArgs = static function (string $structure, string $srcKey) use ($root, $fixtureDir, $sections, $sources): array {
    return [
        $root . '/bin/tpl-transfer-cycle.php',
        $structure,
        $sources[$srcKey],
        $fixtureDir,
        (string) $sections,
        '5',
        'structural',
    ];
};

$report = [
    'meta' => [
        'zendtopCommit' => trim((string) shell_exec(
            'git -C ' . escapeshellarg($zendtopDir) . ' rev-parse HEAD 2>/dev/null',
        )),
        'zendtopVersion' => trim((string) shell_exec(
            'php ' . escapeshellarg($zendtopDir . '/bin/zendtop') . ' --version 2>/dev/null',
        )),
        'extraInternals' => ['ob_start', 'ob_get_clean'],
        'sections' => $sections,
        'workload' => 'structural',
        'opcache' => $opcache,
        'environment' => 'docker php:8.4-cli, zendtop built from source, opcache ' . ($opcache ? 'on' : 'off'),
    ],
    'variants' => [],
];

foreach ($variants as $variantKey => [$structure, $srcKey]) {
    // profiler overhead: identical unprofiled child, in-process wall, median of 5
    $unprofiled = [];
    for ($i = 0; $i < 5; $i++) {
        $cmd = array_merge($dockerBase, ['php'], $opcacheIni, $childArgs($structure, $srcKey));
        $out = [];
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null', $out);
        $row = json_decode(trim(implode('', $out)), true);
        if (is_array($row) && isset($row['harnessTotalMs'])) {
            $unprofiled[] = (float) $row['harnessTotalMs'];
        }
    }
    sort($unprofiled);
    $unprofiledMs = $unprofiled[intdiv(count($unprofiled), 2)] ?? 0.0;

    $ztp = $outDir . '/' . $variantKey . '.ztp';
    @unlink($ztp);
    $captures = [];
    for ($repeat = 0; $repeat < 3; $repeat++) {
        $repeatZtp = $outDir . '/.' . $variantKey . '.repeat' . $repeat . '.ztp';
        @unlink($repeatZtp);
        $cmd = array_merge(
            $dockerBase,
            [
                'php',
                'bin/zendtop',
                'run',
                '--internals=ob_start,ob_get_clean',
                '-o',
                $repeatZtp,
                '--',
                'php',
            ],
            $opcacheIni,
            $childArgs($structure, $srcKey),
        );
        $output = [];
        $code = 0;
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null', $output, $code);

        if (!is_file($repeatZtp)) {
            throw new RuntimeException(
                "zendtop produced no artifact for $variantKey: " . substr(implode(' ', $output), 0, 300),
            );
        }
        $repeatProfile = json_decode((string) file_get_contents($repeatZtp), true);
        if (!is_array($repeatProfile) || !isset($repeatProfile['meta']['wall_ns'])) {
            throw new RuntimeException("unparseable repeated profile for $variantKey");
        }
        $captures[] = [
            'file' => $repeatZtp,
            'wallNs' => (int) $repeatProfile['meta']['wall_ns'],
        ];
    }
    usort($captures, static fn(array $a, array $b): int => $a['wallNs'] <=> $b['wallNs']);
    $selectedCapture = $captures[1];
    rename($selectedCapture['file'], $ztp);
    foreach ($captures as $capture) {
        @unlink($capture['file']);
    }

    $profile = json_decode((string) file_get_contents($ztp), true);
    if (!is_array($profile) || !isset($profile['funcs'])) {
        throw new RuntimeException("unparseable profile for $variantKey");
    }

    // zendtop records each included template as its own `{main:<file>.phtml}`
    // frame — that IS the template inclusion evidence. zendtop 0.2.2 also
    // instruments the two output-buffering calls explicitly selected above,
    // separating them from the closure that owns the surrounding scope logic.
    $categories = [
        'template_inclusion' => ['{main:'],
        'output_buffering' => ['ob_start', 'ob_get_clean'],
        'scope_buffering' => ['Kaly\\Tpl\\ViewEngine::{closure'],
        'variable_validation' => [
            'Kaly\\Tpl\\ViewEngine::assertDataName',
            'Kaly\\Tpl\\TemplateVariableScanner::',
            'preg_match',
        ],
        'path_resolution' => [
            'Kaly\\Tpl\\TemplateLocator::',
            'Kaly\\Tpl\\TemplatePathGuard::',
            'realpath',
            'is_file',
            'file_exists',
        ],
        'context_construction' => [
            'Kaly\\Tpl\\RenderContext::__construct',
            'Kaly\\Tpl\\RenderContext::create',
            'Kaly\\Tpl\\RenderContext::with',
            'Kaly\\Tpl\\RenderContext::enter',
            'Kaly\\Tpl\\Loop::',
            'Kaly\\Tpl\\LoopFrame::',
            'Kaly\\Tpl\\LoopState::',
        ],
        'escaping' => ['Kaly\\Tpl\\DefaultEscaper::', 'Kaly\\Tpl\\AttributeEscaper::', 'htmlspecialchars'],
        'engine_internals' => ['Kaly\\Tpl\\ViewEngine::', 'Kaly\\Tpl\\TemplateRuntime::', 'Kaly\\Tpl\\RenderContext::'],
    ];
    $agg = [];
    foreach (array_keys($categories) as $cat) {
        $agg[$cat] = ['calls' => 0, 'selfNs' => 0, 'inclNs' => 0, 'allocBytes' => 0];
    }
    $agg['other'] = ['calls' => 0, 'selfNs' => 0, 'inclNs' => 0, 'allocBytes' => 0];
    $totalCalls = 0;
    $topSelf = [];
    foreach ($profile['funcs'] as $f) {
        $name = $f['name'] ?? '';
        $self = (int) ($f['self_ns'] ?? 0);
        $calls = (int) ($f['calls'] ?? 0);
        $totalCalls += $calls;
        $topSelf[] = [
            'name' => $name,
            'selfNs' => $self,
            'calls' => $calls,
            'allocBytes' => (int) ($f['self_alloc'] ?? 0),
        ];
        $matched = 'other';
        if (str_starts_with($name, '{main:') && !str_ends_with($name, '.phtml}')) {
            // php entry/bootstrap files are not template inclusion
            $matched = 'other';
        } else {
            foreach ($categories as $cat => $prefixes) {
                foreach ($prefixes as $p) {
                    if (str_starts_with($name, $p) || strcasecmp($name, $p) === 0) {
                        $matched = $cat;
                        break 2;
                    }
                }
            }
        }
        if ($matched === 'other' && str_starts_with($name, 'Kaly\\Tpl\\')) {
            $matched = 'engine_internals';
        }
        $agg[$matched]['calls'] += $calls;
        $agg[$matched]['selfNs'] += $self;
        $agg[$matched]['inclNs'] += (int) ($f['incl_ns'] ?? 0);
        $agg[$matched]['allocBytes'] += (int) ($f['self_alloc'] ?? 0);
    }
    usort($topSelf, static fn(array $a, array $b): int => $b['selfNs'] <=> $a['selfNs']);

    $childInclusiveNs = [];
    foreach (($profile['nodes'] ?? []) as $node) {
        $parent = (int) ($node['parent'] ?? -1);
        $childInclusiveNs[$parent] = ($childInclusiveNs[$parent] ?? 0) + (int) ($node['incl_ns'] ?? 0);
    }
    $treeReconciliationMaxNs = 0;
    foreach (($profile['nodes'] ?? []) as $node) {
        $expected = (int) ($node['self_ns'] ?? 0) + ($childInclusiveNs[(int) $node['id']] ?? 0);
        $treeReconciliationMaxNs = max(
            $treeReconciliationMaxNs,
            abs((int) ($node['incl_ns'] ?? 0) - $expected),
        );
    }

    $profiledWallMs = ($profile['meta']['wall_ns'] ?? 0) / 1e6;
    $report['variants'][$variantKey] = [
        'wallUnprofiledMs' => round($unprofiledMs, 2),
        'wallProfiledMs' => round($profiledWallMs, 2),
        'profileCaptureWallNs' => array_column($captures, 'wallNs'),
        'profileCaptureSelection' => 'median wall_ns of 3 captures',
        'profilerOverheadPct' => round((($profiledWallMs / max($unprofiledMs, 0.1)) - 1) * 100, 1),
        'totalCalls' => $profile['meta']['total_calls'] ?? $totalCalls,
        'treeReconciliationMaxNs' => $treeReconciliationMaxNs,
        'internalsMode' => $profile['meta']['internals_mode'] ?? 'default',
        'unobservedInternalsAttribution' => $profile['meta']['unobserved_internals_attribution'] ?? null,
        'categories' => $agg,
        'topSelf' => array_slice($topSelf, 0, 20),
    ];
    echo
        "$variantKey: profiled (overhead "
            . $report['variants'][$variantKey]['profilerOverheadPct']
            . '%, calls '
            . $report['variants'][$variantKey]['totalCalls']
            . ")\n";
}

file_put_contents($outDir . '/analysis.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "analysis written to $outDir/analysis.json\n";
