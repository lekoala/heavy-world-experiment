<?php

declare(strict_types=1);

use HeavyWorld\DiCost\GraphGenerator;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Phase IV — zendtop profiling of a representative subset of the C2 replay
 * matrix. Profiles explain the unprofiled measurements in
 * di-transfer-cost.json; they never replace them. Profiler overhead is
 * measured separately by running the identical workload unprofiled in the
 * same container.
 *
 * Profiling environment: docker php:8.4-cli with the zendtop extension built
 * from source (pinned commit). The host PHP is a static build that cannot
 * load dynamic extensions — documented compatibility boundary.
 *
 * The profiled process IS the workload child (bin/di-transfer-cycle.php), so
 * the capture covers the entire lifecycle rather than only an orchestrator.
 */

$options = getopt('', ['out::', 'zendtop::']);
$outDir = (string) ($options['out'] ?? 'benchmarks/results/di-transfer-profiles');
if (!str_starts_with($outDir, '/')) {
    $outDir = dirname(__DIR__) . '/' . $outDir;
}
$zendtopDir = (string) ($options['zendtop'] ?? '/tmp/zendtop-build/zendtop');
$root = dirname(__DIR__);

if (!is_file($zendtopDir . '/ext/modules/zendtop.so')) {
    throw new RuntimeException("zendtop extension not built at $zendtopDir — see experiments/di-transfer/README.md");
}
if (!is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

// Representative subset: mixed/200 with 400 unused registrations, assertions
// enabled — the dev configuration where the library versions diverge most.
$size = 200;
$namespace = 'P' . $size . bin2hex(random_bytes(2));
$graph = GraphGenerator::generate('mixed', $size, $namespace);
$dir = $graph['dir'];
$rootSvc = $graph['root'];
$unused = [];
for ($u = 1; $u <= $size * 2; $u++) {
    $short = 'X' . $u;
    $code = '<?php namespace ' . $namespace . ";\n"
        . 'class ' . $short . " {\n"
        . "    public function __construct() {\n"
        . '        \HeavyWorld\DiCost\InstantiationRegistry::increment();' . "\n"
        . "    }\n"
        . "}\n";
    file_put_contents($dir . '/' . $short . '.php', $code);
    $unused[] = $namespace . '\\' . $short;
}
file_put_contents($dir . '/services.json', json_encode(array_merge($graph['services'], $unused)));

$sources = [
    '071' => $root . '/experiments/di-transfer/sources/071',
    '080' => $root . '/experiments/di-transfer/sources/080',
];
$modes = [
    'ref' => ['ref', null],
    'default071' => ['default', '071'],
    'default080' => ['default', '080'],
    'noeager080' => ['noeager', '080'],
];

$childArgs = static function (string $mode, ?string $srcKey) use ($root, $dir, $namespace, $rootSvc, $size, $sources): array {
    return [
        $root . '/bin/di-transfer-cycle.php',
        $mode,
        $srcKey !== null ? $sources[$srcKey] : '-',
        $dir,
        $namespace,
        $rootSvc,
        (string) $size,
    ];
};

$report = ['meta' => [
    'zendtopCommit' => trim((string) shell_exec('git -C ' . escapeshellarg($zendtopDir) . ' rev-parse HEAD 2>/dev/null')),
    'size' => $size,
    'unusedRegistrations' => $size * 2,
    'assertions' => 1,
    'environment' => 'docker php:8.4-cli, zendtop built from source',
], 'modes' => []];

$dockerBase = [
    'docker', 'run', '--rm', '--user', (string) posix_getuid() . ':' . (string) posix_getgid(),
    '-v', $root . ':' . $root,
    '-v', '/tmp:/tmp',
    '-v', $zendtopDir . ':' . $zendtopDir,
    '-w', $zendtopDir,
    'php:8.4-cli',
];

foreach ($modes as $modeKey => [$mode, $srcKey]) {
    // 1. Profiler overhead: the same child unprofiled in the same container,
    //    three samples, median wall.
    // Profiler overhead is measured inside the process: the child reports
    // its own totalMs, and the profiled artifact carries meta.wall_ns for the
    // same lifecycle. Container spawn time is identical in both cases and
    // would only add noise.
    $unprofiled = [];
    for ($i = 0; $i < 5; $i++) {
        $cmd = array_merge($dockerBase, ['php', '-d', 'zend.assertions=1'], $childArgs($mode, $srcKey));
        $out = [];
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null', $out);
        $row = json_decode(trim(implode('', $out)), true);
        if (is_array($row) && isset($row['harnessTotalMs'])) {
            $unprofiled[] = (float) $row['harnessTotalMs'];
        }
    }
    sort($unprofiled);
    $unprofiledMs = $unprofiled[intdiv(count($unprofiled), 2)] ?? 0.0;

    // 2. Profiled run. The wall time of the same command under zendtop gives
    //    the overhead directly, inclusive of container spawn in both cases.
    $ztp = $outDir . '/' . $modeKey . '.ztp';
    @unlink($ztp);
    $t0 = microtime(true);
    $cmd = array_merge($dockerBase, [
        'php', 'bin/zendtop', 'run', '-o', $ztp, '--',
        'php', '-d', 'zend.assertions=1',
    ], $childArgs($mode, $srcKey));
    $output = [];
    $code = 0;
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null', $output, $code);
    $profiledMs = (microtime(true) - $t0) * 1000;

    if (!is_file($ztp)) {
        throw new RuntimeException("zendtop produced no artifact for $modeKey: " . substr(implode(' ', $output), 0, 300));
    }
    $profile = json_decode((string) file_get_contents($ztp), true);
    if (!is_array($profile) || !isset($profile['funcs'])) {
        throw new RuntimeException("unparseable profile for $modeKey");
    }

    // 3. Aggregate the functions into the investigation categories of the
    //    brief. Cumulative allocations are not retained memory: the .ztp mem
    //    field is per-function allocation volume, reported as such.
    $categories = [
        'availability_checks' => ['class_exists', 'interface_exists', 'trait_exists', 'enum_exists'],
        'identifier_normalization' => ['ltrim', 'strtolower', 'strtoupper', 'strtr', 'str_starts_with', 'str_replace', 'preg_replace', 'trim'],
        'reflection' => ['ReflectionClass::__construct', 'ReflectionClass::getConstructor', 'ReflectionClass::getParameters', 'ReflectionMethod::__construct', 'ReflectionNamedType::getName', 'ReflectionClass::newInstanceArgs', 'ReflectionClass::newInstance', 'ReflectionFunction'],
        'autoload' => ['spl_autoload_call', 'include', 'require', 'include_once', 'require_once'],
        'registration' => ['Kaly\\Di\\Definitions::bind', 'Kaly\\Di\\Definitions::configure', 'Kaly\\Di\\Definitions::register'],
        'resolution' => ['Kaly\\Di\\Container::get', 'Kaly\\Di\\Container::resolve', 'Kaly\\Di\\Injector::resolve', 'Kaly\\Di\\Injector::instantiate'],
    ];
    $agg = [];
    foreach ($categories as $cat => $names) {
        $agg[$cat] = ['calls' => 0, 'selfNs' => 0, 'inclNs' => 0, 'memBytes' => 0];
    }
    $agg['other'] = ['calls' => 0, 'selfNs' => 0, 'inclNs' => 0, 'memBytes' => 0];
    $totalSelf = 0;
    $topSelf = [];
    foreach ($profile['funcs'] as $f) {
        $name = $f['name'] ?? '';
        $self = (int) ($f['self_ns'] ?? 0);
        $totalSelf += $self;
        $topSelf[] = ['name' => $name, 'selfNs' => $self, 'calls' => (int) ($f['calls'] ?? 0), 'memBytes' => (int) ($f['self_alloc'] ?? 0)];
        $matched = 'other';
        foreach ($categories as $cat => $names) {
            foreach ($names as $n) {
                if (strcasecmp($name, $n) === 0 || str_starts_with($name, $n)) {
                    $matched = $cat;
                    break 2;
                }
            }
        }
        // Kaly-internal functions without an exact category land in their own
        // bucket so the library's total share is visible.
        if ($matched === 'other' && str_starts_with($name, 'Kaly\\Di\\')) {
            $matched = 'kaly_internal_other';
            if (!isset($agg[$matched])) {
                $agg[$matched] = ['calls' => 0, 'selfNs' => 0, 'inclNs' => 0, 'memBytes' => 0];
            }
        }
        $agg[$matched]['calls'] += (int) ($f['calls'] ?? 0);
        $agg[$matched]['selfNs'] += $self;
        $agg[$matched]['inclNs'] += (int) ($f['incl_ns'] ?? 0);
        $agg[$matched]['memBytes'] += (int) ($f['self_alloc'] ?? 0);
    }
    usort($topSelf, static fn(array $a, array $b): int => $b['selfNs'] <=> $a['selfNs']);

    $profiledWallMs = (($profile['meta']['wall_ns'] ?? 0)) / 1e6;
    $report['modes'][$modeKey] = [
        'wallUnprofiledMs' => round($unprofiledMs, 2),
        'wallProfiledMs' => round($profiledWallMs, 2),
        'profilerOverheadPct' => round(($profiledWallMs / max($unprofiledMs, 0.1) - 1) * 100, 1),
        'meta' => $profile['meta'] ?? [],
        'categories' => $agg,
        'topSelf' => array_slice($topSelf, 0, 25),
        'totalCalls' => $profile['meta']['total_calls'] ?? null,
    ];
    echo "$modeKey: profiled (overhead " . $report['modes'][$modeKey]['profilerOverheadPct'] . "%)\n";
}

file_put_contents($outDir . '/analysis.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "analysis written to $outDir/analysis.json\n";
