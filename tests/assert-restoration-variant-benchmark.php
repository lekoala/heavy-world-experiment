<?php

declare(strict_types=1);

$file = $argv[1] ?? 'benchmarks/results/cross-process-restoration-variants.json';
if (!is_file($file)) {
    fwrite(STDERR, "Restoration benchmark artifact not found: {$file}\n");
    exit(1);
}
$artifact = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$failures = [];
$expectedSql = [
    'r0' => 40,
    'r1' => 38,
    'r2' => 30,
    'r3' => 32,
    'r4' => 22,
];

$cells = $artifact['cells'] ?? [];
if (!is_array($cells)) {
    fwrite(STDERR, "Restoration benchmark artifact has no cells
");
    exit(1);
}
foreach ($cells as $cell) {
    if (!is_array($cell)) {
        $failures[] = 'invalid restoration benchmark cell';
        continue;
    }
    $profile = (string) ($cell['profile'] ?? 'unknown');
    $variant = (string) ($cell['variant'] ?? 'unknown');
    $label = $profile . '/' . $variant;
    $cycles = (int) ($cell['cycles'] ?? 0);
    $measurements = $cell['measurements'] ?? [];
    if ($cycles < 1 || count($measurements) !== $cycles) {
        $failures[] = $label . ' measurement count does not match cycle count';
        continue;
    }
    $summary = $cell['summaries'] ?? [];
    if ((int) ($summary['restorationSqlCountMedian'] ?? 0) !== ($expectedSql[$variant] ?? -1)) {
        $failures[] = $label . ' unexpected restoration SQL count: ' . json_encode($summary);
    }
    if ((int) ($summary['restorationTransactionSqlCountMedian'] ?? 0) !== 2) {
        $failures[] = $label . ' restoration transaction-control count is not exactly BEGIN+COMMIT';
    }
    if (!is_array($measurements)) {
        $failures[] = $label . ' measurements are not an array';
        continue;
    }
    foreach ($measurements as $measurement) {
        if ((int) ($measurement['restorationSqlCount'] ?? 0) !== ($expectedSql[$variant] ?? -1)) {
            $failures[] = $label . ' non-deterministic restoration SQL count in cycle ' . ($measurement['cycle'] ?? '?');
            break;
        }
        if ((int) ($measurement['restorationTransactionSqlCount'] ?? 0) !== 2) {
            $failures[] = $label . ' non-deterministic restoration transaction count in cycle ' . ($measurement['cycle'] ?? '?');
            break;
        }
    }
    $deleted = (int) ($cell['databaseTableStatsDelta']['rows_deleted'] ?? -1);
    if (in_array($variant, ['r3', 'r4'], true) && $deleted !== 0) {
        $failures[] = $label . ' TRUNCATE restoration unexpectedly counted row deletes';
    }
    if (in_array($variant, ['r0', 'r1', 'r2'], true) && $deleted <= 0) {
        $failures[] = $label . ' DELETE restoration did not count row deletes';
    }
}

$variantsSeen = [];
foreach ($cells as $cell) {
    if (is_array($cell)) {
        $variantsSeen[(string) ($cell['variant'] ?? '')] = true;
    }
}
foreach (array_keys($expectedSql) as $variant) {
    if (!isset($variantsSeen[$variant])) {
        $failures[] = 'missing variant ' . $variant;
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL  ' . $failure . "\n");
    }
    exit(1);
}

echo 'Restoration variant benchmark structural assertions passed' . "\n";
