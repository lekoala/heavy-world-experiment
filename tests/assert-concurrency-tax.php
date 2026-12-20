<?php

declare(strict_types=1);

/**
 * Structural assertions for the Concurrency Tax phase-A artifact.
 * No wall-clock thresholds and no performance ranking assertions.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/concurrency-tax.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || ($artifact['suite'] ?? null) !== 'concurrency-tax') {
    fwrite(STDERR, 'invalid concurrency-tax artifact' . PHP_EOL);
    exit(1);
}

$failures = [];
function ct(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}
$int = static function (mixed $value): int {
    return is_numeric($value) ? (int) $value : -1;
};

ct(($artifact['phase'] ?? null) === 'phase-a-io-multiplexing-feasibility', 'phase identifier', $failures);
$config = $artifact['configuration'] ?? [];
ct(is_array($config), 'configuration object', $failures);
$sizes = array_map('intval', is_array($config['sizes'] ?? null) ? $config['sizes'] : []);
$variants = is_array($config['variants'] ?? null) ? $config['variants'] : [];
$repetitions = $int($config['repetitions'] ?? null);
$active = $int($config['activePerWave'] ?? null);
$waves = $int($config['waves'] ?? null);
$churnRounds = $int($config['churnRounds'] ?? null);
$churnCount = $int($config['churnCount'] ?? null);
ct($sizes !== [], 'non-empty sizes', $failures);
ct($variants !== [], 'non-empty variants', $failures);
ct($repetitions > 0, 'positive repetitions', $failures);
ct($active > 0 && $waves > 0, 'positive wakeup shape', $failures);

$samples = $artifact['samples'] ?? [];
ct(is_array($samples) && $samples !== [], 'sample list present', $failures);
$byKey = [];
if (is_array($samples)) {
    foreach ($samples as $sample) {
        if (is_array($sample) && isset($sample['variant'], $sample['size'], $sample['repetition'])) {
            $byKey[$sample['size'] . ':' . $sample['variant'] . ':' . $sample['repetition']][] = $sample;
        }
    }
}

foreach ($sizes as $size) {
    foreach ($variants as $variant) {
        for ($repetition = 0; $repetition < $repetitions; $repetition++) {
            $key = $size . ':' . $variant . ':' . $repetition;
            ct(isset($byKey[$key]) && count($byKey[$key]) === 1, 'exactly one sample for ' . $key, $failures);
        }
    }
}

$validVariants = ['stream-select', 'io-poll-poll', 'io-poll-epoll'];
foreach ($variants as $variant) {
    ct(in_array($variant, $validVariants, true), 'known variant ' . $variant, $failures);
}

$all = [];
if (is_array($samples)) {
    foreach ($samples as $sample) {
        if (is_array($sample)) {
            $all[] = $sample;
        }
    }
}

foreach ($all as $sample) {
    $label = ($sample['variant'] ?? '?') . '@' . ($sample['size'] ?? '?') . '#' . ($sample['repetition'] ?? '?');
    ct(($sample['setup']['connections'] ?? null) === ($sample['size'] ?? null), $label . ': connection count', $failures);
    ct(!isset($sample['processFailure']), $label . ': no child process failure', $failures);

    if (($sample['correct'] ?? false) === true) {
        ct(($sample['registration']['watchers'] ?? null) === ($sample['size'] ?? null), $label . ': registration watcher count', $failures);
        ct(is_numeric($sample['memory']['connectionDeltaBytes'] ?? null), $label . ': connection memory delta present', $failures);
        ct(is_numeric($sample['memory']['watcherDeltaBytes'] ?? null), $label . ': watcher memory delta present', $failures);
        ct(($sample['idle']['events'] ?? -1) === 0, $label . ': idle remains eventless', $failures);
        ct(($sample['idle']['correctlyIdle'] ?? false) === true, $label . ': idle correctness flag', $failures);

        $expectedBytes = min($active, (int) $sample['size']) * $waves;
        ct(($sample['wakeup']['bytesRead'] ?? null) === $expectedBytes, $label . ': wakeup byte count', $failures);
        ct(($sample['verification']['checksumMatch'] ?? false) === true, $label . ': wakeup checksum', $failures);
        ct(($sample['wakeup']['readinessEvents'] ?? null) === $expectedBytes, $label . ': one readiness notification per activated connection and wave', $failures);
        ct(($sample['wakeup']['waitCalls'] ?? 0) > 0, $label . ': wakeup wait calls', $failures);

        $expectedChurnOperations = $churnRounds * min($churnCount, (int) $sample['size']);
        ct(($sample['churn']['operations'] ?? null) === $expectedChurnOperations, $label . ': churn operation count', $failures);
    } else {
        ct(is_array($sample['failure'] ?? null), $label . ': failed samples retain failure evidence', $failures);
    }

    if (($sample['variant'] ?? null) === 'io-poll-epoll' && ($sample['correct'] ?? false) === true) {
        ct(($sample['registration']['backend'] ?? null) === 'Epoll', $label . ': epoll backend identity', $failures);
    }
    if (($sample['variant'] ?? null) === 'io-poll-poll' && ($sample['correct'] ?? false) === true) {
        ct(($sample['registration']['backend'] ?? null) === 'Poll', $label . ': poll backend identity', $failures);
    }
}

if (in_array('io-poll-epoll', $variants, true)) {
    ct(($artifact['environment']['ioPollAvailable'] ?? false) === true, 'Io\\Poll capability recorded', $failures);
    ct(in_array('Epoll', $artifact['environment']['ioPollBackends'] ?? [], true), 'epoll backend availability recorded', $failures);
}

// Descriptor-number overflow is negative evidence, not noise. With 1,024
// loopback pairs the process necessarily owns at least 2,048 socket
// descriptors, so a stock FD_SETSIZE=1024 stream_select build cannot scan the
// high-numbered accepted sockets. The failure must remain explicit when that
// scale is part of the protocol on a stock Linux runtime.
if (in_array('stream-select', $variants, true) && max($sizes) >= 1024) {
    $maxSize = max($sizes);
    $selectSamples = array_values(array_filter($all, static fn (array $sample): bool => ($sample['variant'] ?? null) === 'stream-select' && ($sample['size'] ?? null) === $maxSize));
    $explicitFdFailures = array_values(array_filter($selectSamples, static function (array $sample): bool {
        $message = (string) ($sample['failure']['message'] ?? '');
        return str_contains($message, 'FD_SETSIZE') || str_contains($message, 'descriptors numbered');
    }));
    ct(count($explicitFdFailures) === count($selectSamples) && $selectSamples !== [], 'stream-select FD_SETSIZE overflow is explicit at max scale', $failures);
}

// Every included variant must remain functionally correct. The only accepted
// exception in the pinned Linux protocol is the explicit stream_select()
// descriptor-overflow failure validated above.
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
        ct(count($correct) === count($cell) && $cell !== [], 'all samples correct outside expected select overflow: ' . $variant . '@' . $size, $failures);
    }
}

$summary = $artifact['summary'] ?? [];
ct(is_array($summary) && count($summary) >= count($sizes) * count($variants), 'summary covers matrix', $failures);

if ($failures !== []) {
    fwrite(STDERR, 'concurrency-tax assertions failed:' . PHP_EOL . ' - ' . implode(PHP_EOL . ' - ', $failures) . PHP_EOL);
    exit(1);
}
echo 'concurrency-tax assertions passed' . PHP_EOL;
