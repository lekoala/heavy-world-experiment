<?php

declare(strict_types=1);

/**
 * Structural assertions for the Concurrency Tax phase-B economics artifact.
 * No wall-clock thresholds and no performance ranking assertions.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/concurrency-economics.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || ($artifact['suite'] ?? null) !== 'concurrency-economics') {
    fwrite(STDERR, 'invalid concurrency-economics artifact' . PHP_EOL);
    exit(1);
}

$failures = [];
function ce(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}
$int = static function (mixed $value): int {
    return is_numeric($value) ? (int) $value : -1;
};

ce(($artifact['phase'] ?? null) === 'phase-b-concurrency-economics', 'phase identifier', $failures);
$config = $artifact['configuration'] ?? [];
ce(is_array($config), 'configuration object', $failures);
$sizes = array_map('intval', is_array($config['sizes'] ?? null) ? $config['sizes'] : []);
$activityDenominators = array_map('intval', is_array($config['activityDenominators'] ?? null) ? $config['activityDenominators'] : []);
$lifetimes = array_map('intval', is_array($config['lifetimes'] ?? null) ? $config['lifetimes'] : []);
$variants = is_array($config['variants'] ?? null) ? $config['variants'] : [];
$repetitions = $int($config['repetitions'] ?? null);
$cycles = $int($config['cycles'] ?? null);
$idleWaits = $int($config['idleWaitsPerCycle'] ?? null);
ce($sizes !== [], 'non-empty sizes', $failures);
ce($activityDenominators !== [], 'non-empty activity denominators', $failures);
ce($lifetimes !== [], 'non-empty lifetimes', $failures);
ce($variants !== [], 'non-empty variants', $failures);
ce($repetitions > 0 && $cycles > 0 && $idleWaits >= 0, 'positive workload shape', $failures);

$samples = $artifact['samples'] ?? [];
ce(is_array($samples) && $samples !== [], 'sample list present', $failures);
$byKey = [];
$all = [];
if (is_array($samples)) {
    foreach ($samples as $sample) {
        if (!is_array($sample)) {
            continue;
        }
        $all[] = $sample;
        if (isset($sample['variant'], $sample['size'], $sample['activityDenominator'], $sample['lifetime'], $sample['repetition'])) {
            $key = $sample['size'] . ':' . $sample['activityDenominator'] . ':' . $sample['lifetime'] . ':' . $sample['variant'] . ':' . $sample['repetition'];
            $byKey[$key][] = $sample;
        }
    }
}

foreach ($sizes as $size) {
    foreach ($activityDenominators as $activityDenominator) {
        foreach ($lifetimes as $lifetime) {
            foreach ($variants as $variant) {
                for ($repetition = 0; $repetition < $repetitions; $repetition++) {
                    $key = $size . ':' . $activityDenominator . ':' . $lifetime . ':' . $variant . ':' . $repetition;
                    ce(isset($byKey[$key]) && count($byKey[$key]) === 1, 'exactly one sample for ' . $key, $failures);
                }
            }
        }
    }
}

$validVariants = ['stream-select', 'io-poll-poll', 'io-poll-epoll'];
foreach ($variants as $variant) {
    ce(in_array($variant, $validVariants, true), 'known variant ' . $variant, $failures);
}

foreach ($all as $sample) {
    $label = ($sample['variant'] ?? '?') . '@' . ($sample['size'] ?? '?') . '/' . ($sample['activityDenominator'] ?? '?') . '/L' . ($sample['lifetime'] ?? '?') . '#' . ($sample['repetition'] ?? '?');
    ce(($sample['setup']['connections'] ?? null) === ($sample['size'] ?? null), $label . ': connection count', $failures);
    ce(!isset($sample['processFailure']), $label . ': no child process failure', $failures);

    $size = $int($sample['size'] ?? null);
    $activityDenominator = $int($sample['activityDenominator'] ?? null);
    $lifetime = $int($sample['lifetime'] ?? null);
    $active = max(1, intdiv($size + $activityDenominator - 1, $activityDenominator));
    $expectedBytes = $active * $cycles;
    $expectedReplacements = expectedReplacementCount($size, $lifetime, $cycles);

    if (($sample['correct'] ?? false) === true) {
        ce(($sample['activityPerCycle'] ?? null) === $active, $label . ': activity count', $failures);
        ce(($sample['registration']['watchers'] ?? null) === $size, $label . ': registration watcher count', $failures);
        ce(is_numeric($sample['memory']['connectionDeltaBytes'] ?? null), $label . ': connection memory delta present', $failures);
        ce(is_numeric($sample['memory']['watcherDeltaBytes'] ?? null), $label . ': watcher memory delta present', $failures);
        ce(($sample['workload']['cycles'] ?? null) === $cycles, $label . ': cycle count', $failures);
        ce(($sample['workload']['idleWaitCalls'] ?? null) === $cycles * $idleWaits, $label . ': idle wait count', $failures);
        ce(($sample['workload']['idleEvents'] ?? -1) === 0, $label . ': idle remains eventless', $failures);
        ce(($sample['workload']['bytesRead'] ?? null) === $expectedBytes, $label . ': byte count', $failures);
        ce(($sample['verification']['checksumMatch'] ?? false) === true, $label . ': checksum', $failures);
        ce(($sample['workload']['readinessEvents'] ?? null) === $expectedBytes, $label . ': one readiness notification per activation', $failures);
        ce(($sample['workload']['dispatchWaitCalls'] ?? 0) >= $cycles, $label . ': dispatch wait count', $failures);
        ce(($sample['workload']['replacements'] ?? null) === $expectedReplacements, $label . ': replacement count', $failures);
        ce(($sample['verification']['replacementsMatch'] ?? false) === true, $label . ': replacement verification', $failures);
        ce(($sample['verification']['idleWasEmpty'] ?? false) === true, $label . ': idle verification', $failures);
    } else {
        ce(is_array($sample['failure'] ?? null), $label . ': failed samples retain failure evidence', $failures);
    }

    if (($sample['variant'] ?? null) === 'io-poll-epoll' && ($sample['correct'] ?? false) === true) {
        ce(($sample['registration']['backend'] ?? null) === 'Epoll', $label . ': epoll backend identity', $failures);
    }
    if (($sample['variant'] ?? null) === 'io-poll-poll' && ($sample['correct'] ?? false) === true) {
        ce(($sample['registration']['backend'] ?? null) === 'Poll', $label . ': poll backend identity', $failures);
    }
}

if (in_array('io-poll-epoll', $variants, true)) {
    ce(($artifact['environment']['ioPollAvailable'] ?? false) === true, 'Io\\Poll capability recorded', $failures);
    ce(in_array('Epoll', $artifact['environment']['ioPollBackends'] ?? [], true), 'epoll backend availability recorded', $failures);
}

if (in_array('stream-select', $variants, true) && max($sizes) >= 1024) {
    $maxSize = max($sizes);
    $selectSamples = array_values(array_filter($all, static fn (array $sample): bool => ($sample['variant'] ?? null) === 'stream-select' && ($sample['size'] ?? null) === $maxSize));
    $explicitFdFailures = array_values(array_filter($selectSamples, static function (array $sample): bool {
        $message = (string) ($sample['failure']['message'] ?? '');
        return str_contains($message, 'FD_SETSIZE') || str_contains($message, 'descriptors numbered');
    }));
    ce(count($explicitFdFailures) === count($selectSamples) && $selectSamples !== [], 'stream-select FD_SETSIZE overflow is explicit at max scale', $failures);
}

foreach ($sizes as $size) {
    foreach ($variants as $variant) {
        if ($size >= 1024 && $variant === 'stream-select') {
            continue;
        }
        if ($variant !== 'stream-select' && !($artifact['environment']['ioPollAvailable'] ?? false)) {
            continue;
        }
        $cell = array_values(array_filter($all, static fn (array $sample): bool => ($sample['variant'] ?? null) === $variant && ($sample['size'] ?? null) === $size));
        $correct = array_values(array_filter($cell, static fn (array $sample): bool => ($sample['correct'] ?? false) === true));
        ce(count($correct) === count($cell) && $cell !== [], 'all samples correct outside expected select overflow: ' . $variant . '@' . $size, $failures);
    }
}

$summary = $artifact['summary'] ?? [];
ce(is_array($summary) && count($summary) >= count($sizes) * count($activityDenominators) * count($lifetimes) * count($variants), 'summary covers matrix', $failures);

if ($failures !== []) {
    fwrite(STDERR, 'concurrency-economics assertions failed:' . PHP_EOL . ' - ' . implode(PHP_EOL . ' - ', $failures) . PHP_EOL);
    exit(1);
}
echo 'concurrency-economics assertions passed' . PHP_EOL;

function expectedReplacementCount(int $size, int $lifetime, int $cycles): int
{
    $count = 0;
    for ($index = 0; $index < $size; $index++) {
        $age = $index % $lifetime;
        for ($cycle = 0; $cycle < $cycles; $cycle++) {
            $age++;
            if ($age >= $lifetime) {
                $count++;
                $age = 0;
            }
        }
    }
    return $count;
}
