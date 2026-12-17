<?php

declare(strict_types=1);

use HeavyWorld\TplTransfer\TransferFixtures;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Phase IV iteration 2 — kaly-tpl optimization transfer orchestrator. Spawns
 * fresh docker processes (php:8.4-cli) for each cell of the matrix:
 *
 *   variants   : item070 (T-A), item080 (T-B), list070 (T-C0), list080 (T-C),
 *                inline080 (T-D) — consumer structure × library revision
 *   sizes      : 5, 20, 50 sections × 10 items
 *   workloads  : structural (escaping only), presentation (formatting per item)
 *   opcache    : off and on, in the SAME docker image — the environment never
 *                confounds the OPcache dimension
 *
 * Measurements are interleaved: every sample round spawns all variants in
 * rotated order. Output equivalence across variants is verified per cell by
 * the parent, outside every timed section. T-C0 is the attribution control:
 * the granularity change was already possible before 0.8.0.
 */

$options = getopt('', ['out::', 'sizes::', 'samples::', 'workloads::']);
$outFile = (string) ($options['out'] ?? 'benchmarks/results/tpl-transfer-cost.json');
$sizes = array_map('intval', explode(',', (string) ($options['sizes'] ?? '5,20,50')));
$samples = (int) ($options['samples'] ?? 3);
$workloads = explode(',', (string) ($options['workloads'] ?? 'structural,presentation'));
$started = microtime(true);
$root = dirname(__DIR__);

$sources = [
    '070' => $root . '/experiments/tpl-transfer/sources/070',
    '080' => $root . '/experiments/tpl-transfer/sources/080',
];
foreach ($sources as $dir) {
    if (!is_dir($dir . '/src')) {
        throw new RuntimeException('pinned sources missing — run php bin/tpl-transfer-setup.php first');
    }
}

$variants = [
    // key => [structure, sourceKey]
    'item070' => ['item', '070'],
    'item080' => ['item', '080'],
    'list070' => ['list', '070'],
    'list080' => ['list', '080'],
    'inline080' => ['inline', '080'],
];

$median = static function (array $values): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    return (float) $values[intdiv(count($values), 2)];
};

$spawn = static function (
    string $structure,
    string $src,
    string $fixtureDir,
    int $sections,
    int $renders,
    string $workload,
    bool $opcache,
) use ($root): array {
    $renders = 5;
    $childArgs = [
        $root . '/bin/tpl-transfer-cycle.php',
        $structure,
        $src,
        $fixtureDir,
        (string) $sections,
        (string) $renders,
        $workload,
    ];
    $ini = $opcache ? ['-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable'] : ['-d', 'opcache.enable_cli=0'];
    $cmd = array_merge(
        [
            'docker',
            'run',
            '--rm',
            '--user',
            (string) posix_getuid() . ':' . (string) posix_getgid(),
            '-v',
            $root . ':' . $root,
            '-v',
            '/tmp:/tmp',
            '-w',
            $root,
            'php:8.4-cli',
            'php',
        ],
        $ini,
        $childArgs,
    );
    $command = implode(' ', array_map('escapeshellarg', $cmd));
    $output = [];
    $code = 0;
    exec($command . ' 2>/dev/null', $output, $code);
    $line = trim(implode('', $output));
    $data = json_decode($line, true);
    if ($code !== 0 || !is_array($data)) {
        throw new RuntimeException(
            "child failed for $structure opcache=" . ($opcache ? 'on' : 'off') . ': ' . substr($line, 0, 400),
        );
    }
    return $data;
};

$metrics = [
    'bootstrapMs',
    'engineInitMs',
    'dataPrepMs',
    'firstRenderMs',
    'warmRenderMedianMs',
    'warmRendersTotalMs',
    'pureRenderLifecycleMs',
    'lifecycleMs',
    'correctnessHashingMs',
    'memoryPeakBytes',
    'memoryEndOfCycleBytes',
    'cpuUserMs',
    'cpuSysMs',
    'harnessTotalMs',
];

$cells = [];

foreach ($workloads as $workload) {
    foreach ($sizes as $size) {
        $fixture = TransferFixtures::generate(sys_get_temp_dir(), $size, $workload);
        $fixtureDir = $fixture['dir'];

        foreach ([false, true] as $opcache) {
            $cellKey = implode('|', [$workload, "sections$size", $opcache ? 'opcache-on' : 'opcache-off']);
            echo "cell $cellKey\n";
            $cell = ['sections' => $size, 'workload' => $workload, 'opcache' => $opcache, 'variants' => []];

            $variantKeys = array_keys($variants);
            $runsByVariant = array_fill_keys($variantKeys, []);
            for ($s = 0; $s < $samples; $s++) {
                $rotated = array_merge(
                    array_slice($variantKeys, $s % count($variantKeys)),
                    array_slice($variantKeys, 0, $s % count($variantKeys)),
                );
                foreach ($rotated as $variantKey) {
                    [$structure, $srcKey] = $variants[$variantKey];
                    $runsByVariant[$variantKey][] = $spawn(
                        $structure,
                        $sources[$srcKey],
                        $fixtureDir,
                        $size,
                        5,
                        $workload,
                        $opcache,
                    );
                }
            }
            foreach ($variants as $variantKey => [$structure, $srcKey]) {
                $runs = $runsByVariant[$variantKey];
                $agg = ['samples' => $runs];
                foreach ($metrics as $m) {
                    $agg[$m] = round($median(array_map(static fn(array $r): float => (float) ($r[$m] ?? 0), $runs)), 4);
                }
                $first = $runs[0] ?? [];
                $agg['outputHashes'] = $first['outputHashes'] ?? [];
                $agg['outputLength'] = $first['outputLength'] ?? 0;
                $agg['opcacheActive'] = $first['opcacheActive'] ?? null;
                $cell['variants'][$variantKey] = $agg;
            }

            // Output equivalence across variants, computed by the parent
            // outside every timed section: all variants of a cell must emit
            // byte-identical output for the same data.
            $referenceHashes = $cell['variants']['inline080']['outputHashes'] ?? [];
            $equivalent = true;
            foreach ($cell['variants'] as $variantKey => $agg) {
                if (($agg['outputHashes'] ?? []) !== $referenceHashes) {
                    $equivalent = false;
                }
            }
            $cell['outputEquivalentAcrossVariants'] = $equivalent;
            $cells[$cellKey] = $cell;
        }
    }
}

$composerLock = json_decode((string) file_get_contents($root . '/composer.lock'), true);
$locked = [];
foreach (array_merge($composerLock['packages'] ?? [], $composerLock['packages-dev'] ?? []) as $p) {
    $locked[$p['name']] = $p['version'];
}

$artifact = [
    'meta' => [
        'experiment' => 'Phase IV — The Optimization Transfer, iteration 2: template rendering revisited',
        'phpVersion' => PHP_VERSION,
        'dockerImage' => 'php:8.4-cli',
        'date' => gmdate('c'),
        'samples' => $samples,
        'sizes' => $sizes,
        'workloads' => $workloads,
        'wallSeconds' => round(microtime(true) - $started, 2),
        'kalyTplRevisions' => [
            '0.7.0' => '288ec1d810bdff4620c923be4f6cf061d12579ea',
            '0.8.0' => '6e718b73a014448fbd6502c0544e52a36de2db40',
        ],
        'lockedDependencies' => $locked,
        'relevantDevDependencies' => [
            'lekoala/kaly-tpl' => $locked['lekoala/kaly-tpl'] ?? null,
            'lekoala/kaly-contracts' => $locked['lekoala/kaly-contracts'] ?? null,
        ],
        'note' => 'OPcache on/off within the same docker image. Output equivalence across variants is byte-level per render seed. Timings environment-dependent; hashes and counts structural.',
    ],
    'cells' => $cells,
];

if (!is_dir(dirname($outFile))) {
    mkdir(dirname($outFile), 0777, true);
}
file_put_contents($outFile, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "artifact written to $outFile (" . round(microtime(true) - $started, 1) . "s)\n";
