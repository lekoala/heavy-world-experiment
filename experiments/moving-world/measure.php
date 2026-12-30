<?php

declare(strict_types=1);

/**
 * Repeated Moving World measurement driver.
 *
 * Executes the immutable harness in independent runs, verifies that structural
 * results and canonical ground-truth hashes are stable, and publishes timing
 * medians with every raw repetition nested in the artifact.
 */

$options = getopt('', ['profile::', 'iterations::', 'sessions::', 'out::']);
$profile = (string) ($options['profile'] ?? 'small');
$iterations = max(1, (int) ($options['iterations'] ?? 3));
$sessions = max(1, (int) ($options['sessions'] ?? 2));
$out = (string) ($options['out'] ?? 'benchmarks/results/moving-world.json');
$root = dirname(__DIR__, 2);
if (!str_starts_with($out, '/')) {
    $out = $root . '/' . $out;
}
if (!in_array($profile, ['probe', 'small', 'standard', 'heavy'], true)) {
    fwrite(STDERR, "Unknown profile {$profile}\n");
    exit(2);
}

/** @param list<string> $command */
function run(array $command): void
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start repeated measurement');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) {
        throw new RuntimeException("Repeated measurement failed\n" . $stdout . $stderr);
    }
    echo $stdout;
}

/** @param list<int|float> $values */
function median(array $values): int|float
{
    sort($values);
    $count = count($values);
    $middle = intdiv($count, 2);
    if ($count % 2 === 1) {
        return $values[$middle];
    }
    return ($values[$middle - 1] + $values[$middle]) / 2;
}

$repetitions = [];
for ($iteration = 1; $iteration <= $iterations; $iteration++) {
    $run = 'mwr' . $iteration . bin2hex(random_bytes(3));
    $iterationOut = $root . '/runtime/moving-world/repetition-' . $run . '.json';
    run([
        'php',
        $root . '/experiments/moving-world/harness.php',
        '--profile=' . $profile,
        '--sessions=' . $sessions,
        '--run=' . $run,
        '--out=' . $iterationOut,
    ]);
    $decoded = json_decode((string) file_get_contents($iterationOut), true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Malformed repetition artifact');
    }
    $decoded['repetition'] = $iteration;
    $repetitions[] = $decoded;
    unlink($iterationOut);
}

$first = $repetitions[0];
$firstTruthHashes = array_map(static fn (array $row): string => (string) $row['canonicalSha256'], $first['groundTruth']);
foreach ($repetitions as $index => $repetition) {
    $hashes = array_map(static fn (array $row): string => (string) $row['canonicalSha256'], $repetition['groundTruth']);
    if ($hashes !== $firstTruthHashes) {
        throw new RuntimeException('Ground-truth canonical hashes differ across repetitions at repetition ' . ($index + 1));
    }
}

$summaryNumeric = [
    'sessions',
    'artifactConstructions',
    'artifactRestorations',
    'validCacheHits',
    'necessaryInvalidations',
    'unnecessaryInvalidations',
    'undetectedStaleArtifacts',
    'filesInspected',
    'bytesInspected',
    'validationExecutions',
    'workerFailures',
];
$timingNumeric = [
    'validityCheckingMs',
    'validityCheckingCpuMs',
    'constructionMs',
    'constructionCpuMs',
    'restorationMs',
    'restorationCpuMs',
    'validationMs',
    'validationCpuMs',
    'cumulativeWorkflowMs',
    'cumulativeWorkflowCpuMs',
];
$sqlNumeric = [
    'seedSqlCount',
    'snapshotSqlCount',
    'restorationSqlCount',
    'validationSqlCount',
    'transactionSqlCount',
];

$summaries = [];
foreach (array_keys($first['summaries']) as $strategy) {
    $summary = [];
    foreach (array_merge($summaryNumeric, $sqlNumeric) as $key) {
        $values = array_map(static fn (array $repetition): int|float => $repetition['summaries'][$strategy][$key], $repetitions);
        if (count(array_unique($values)) !== 1) {
            throw new RuntimeException("Structural summary {$strategy}/{$key} differs across repetitions");
        }
        $summary[$key] = $values[0];
    }
    foreach ($timingNumeric as $key) {
        $values = array_map(static fn (array $repetition): int|float => $repetition['summaries'][$strategy][$key], $repetitions);
        $summary[$key] = round(median($values), 3);
    }
    $summaries[$strategy] = $summary;
}

$artifact = $first;
$artifact['iterations'] = $iterations;
$artifact['run'] = 'moving-world-repeated-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(2));
$artifact['meta']['generatedAt'] = gmdate(DATE_ATOM);
$artifact['meta']['repetitionPolicy'] = 'top-level timings are medians across independent repetitions; structural counts must be identical; raw repetitions are embedded';
$artifact['meta']['cellScope'] = 'top-level cells are the first repetition for protocol shape; every repetition is embedded under repetitions';
$artifact['summaries'] = $summaries;
$artifact['repetitions'] = $repetitions;
$artifact['harnessWallMs'] = round(median(array_map(static fn (array $repetition): float => (float) $repetition['harnessWallMs'], $repetitions)), 3);

$directory = dirname($out);
if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
    throw new RuntimeException('Cannot create artifact directory');
}
file_put_contents($out, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'moving-world repeated artifact: ' . $out . "\n";
