<?php

declare(strict_types=1);

/**
 * Re-analyzes the zendtop .ztp artifacts of the C2 replay without re-profiling.
 * Categories follow the investigation list of the Phase IV brief, mapped onto
 * the actual kaly-di call graph observed in the profiles.
 */

$dir = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/di-transfer-profiles';
if (!is_dir($dir)) {
    throw new RuntimeException("no profile directory at $dir");
}

// The brief's investigation list, mapped to the observed call graph. Guard
// functions are the availability/diagnostic checks; canonical*/normalize*/
// writableId are identifier normalization; resolution splits into instance
// lookups (get/has) and constructor/parameter resolution.
$categories = [
    'availability_checks' => ['class_exists', 'interface_exists', 'trait_exists', 'Kaly\\Di\\DefinitionGuard::assertMatchesClassId', 'Kaly\\Di\\DefinitionGuard::assertNotDefined', 'Kaly\\Di\\ArgumentGuard::'],
    'identifier_normalization' => ['Kaly\\Di\\ReflectionCache::canonicalName', 'Kaly\\Di\\ReflectionCache::key', 'Kaly\\Di\\Container::canonicalId', 'Kaly\\Di\\DefinitionGuard::normalizeId', 'Kaly\\Di\\DefinitionGuard::isCanonicalId', 'Kaly\\Di\\DefinitionGuard::isClassId', 'Kaly\\Di\\Definitions::writableId', 'Kaly\\Di\\Definitions::aliasFor', 'Kaly\\Di\\TypeMatcher::className'],
    'reflection' => ['Kaly\\Di\\ReflectionCache::reflection', 'Kaly\\Di\\Reflection::', 'ReflectionClass::', 'ReflectionMethod::', 'ReflectionNamedType::', 'ReflectionParameter::', 'ReflectionType::'],
    'autoload' => ['spl_autoload_call'],
    'definition_registration' => ['Kaly\\Di\\Definitions::bind', 'Kaly\\Di\\Definitions::expand', 'Kaly\\Di\\Definitions::configure'],
    'parameter_resolution' => ['Kaly\\Di\\Parameters::', 'Kaly\\Di\\Container::resolveConstructorArguments'],
    'instance_lookups' => ['Kaly\\Di\\Container::get', 'Kaly\\Di\\Container::has', 'Kaly\\Di\\Container::hasEntry'],
    'callback_handling' => ['Kaly\\Di\\Definitions::callbacksForClass', 'Kaly\\Di\\Definitions::namedParameters', 'Kaly\\Di\\Definitions::allParametersFor', 'Kaly\\Di\\DefinitionGuard::mergeConfiguredParameters'],
    'container_resolution' => ['Kaly\\Di\\Container::resolve', 'Kaly\\Di\\Container::build', 'Kaly\\Di\\Container::configure', 'Kaly\\Di\\Injector::'],
];

$match = static function (string $name) use ($categories): string {
    foreach ($categories as $cat => $prefixes) {
        foreach ($prefixes as $p) {
            if (str_starts_with($name, $p) || strcasecmp($name, $p) === 0) {
                return $cat;
            }
        }
    }
    if (str_starts_with($name, 'Kaly\\Di\\')) {
        return 'kaly_other';
    }
    return 'non_kaly';
};

$existing = [];
if (is_file($dir . '/analysis.json')) {
    $existing = json_decode((string) file_get_contents($dir . '/analysis.json'), true)['modes'] ?? [];
}
$report = ['modes' => []];
foreach (glob($dir . '/*.ztp') as $ztp) {
    $mode = basename($ztp, '.ztp');
    $profile = json_decode((string) file_get_contents($ztp), true);
    if (!is_array($profile) || !isset($profile['funcs'])) {
        continue;
    }
    $agg = [];
    foreach ($profile['funcs'] as $f) {
        $cat = $match((string) ($f['name'] ?? ''));
        if (!isset($agg[$cat])) {
            $agg[$cat] = ['calls' => 0, 'selfNs' => 0, 'inclNs' => 0, 'selfAllocBytes' => 0, 'inclAllocBytes' => 0];
        }
        $agg[$cat]['calls'] += (int) ($f['calls'] ?? 0);
        $agg[$cat]['selfNs'] += (int) ($f['self_ns'] ?? 0);
        $agg[$cat]['inclNs'] += (int) ($f['incl_ns'] ?? 0);
        // Cumulative allocation volume is not retained memory: self_alloc is
        // the bytes allocated while the function itself ran, whether or not
        // they were released afterwards.
        $agg[$cat]['selfAllocBytes'] += (int) ($f['self_alloc'] ?? 0);
        $agg[$cat]['inclAllocBytes'] += (int) ($f['incl_alloc'] ?? 0);
    }
    $top = array_map(static fn(array $f): array => [
        'name' => $f['name'], 'selfNs' => (int) $f['self_ns'], 'calls' => (int) $f['calls'], 'selfAllocBytes' => (int) ($f['self_alloc'] ?? 0),
    ], $profile['funcs']);
    usort($top, static fn(array $a, array $b): int => $b['selfNs'] <=> $a['selfNs']);
    $report['modes'][$mode] = [
        'wallUnprofiledMs' => $existing[$mode]['wallUnprofiledMs'] ?? null,
        'wallProfiledMs' => $existing[$mode]['wallProfiledMs'] ?? null,
        'profilerOverheadPct' => $existing[$mode]['profilerOverheadPct'] ?? null,
        'meta' => $profile['meta'] ?? [],
        'categories' => $agg,
        'topSelf' => array_slice($top, 0, 25),
    ];
}
ksort($report['modes']);
file_put_contents($dir . '/analysis.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "re-analyzed " . count($report['modes']) . " profiles into $dir/analysis.json\n";
