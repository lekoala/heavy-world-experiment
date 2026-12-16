<?php

declare(strict_types=1);

/**
 * Aggregates the per-repetition JSON lines produced by the Playwright
 * e2e-preparation spec into the published artifact. Raw repetitions are
 * preserved; ratios are computed per repetition before being aggregated.
 */

$options = getopt('', ['in::', 'out::']);
$in = (string) ($options['in'] ?? 'benchmarks/results/e2e-preparation.jsonl');
$out = (string) ($options['out'] ?? 'benchmarks/results/e2e-preparation.json');

if (!is_file($in)) {
    fwrite(STDERR, 'missing input: ' . $in . PHP_EOL);
    exit(2);
}
$reps = [];
foreach (file($in) ?: [] as $line) {
    $row = json_decode((string) $line, true);
    if (is_array($row) && isset($row['variant'])) {
        $reps[$row['variant']][] = $row;
    }
}

$median = static function (array $values): float {
    sort($values);
    $n = count($values);
    return $n === 0 ? 0.0 : round((float) $values[(int) (($n - 1) / 2)], 2);
};

$phases = ['restorationMs', 'httpPreparationMs', 'browserContextMs', 'navigationMs', 'behaviorMs', 'assertionMs', 'cleanupMs', 'preparationMs', 'totalMs'];
$variants = [];
foreach ($reps as $variant => $rows) {
    $cell = ['reps' => count($rows)];
    foreach ($phases as $phase) {
        $cell[$phase] = $median(array_map(static fn (array $r): float => (float) ($r[$phase] ?? 0), $rows));
    }
    $cell['navigationCount'] = $median(array_map(static fn (array $r): float => (float) ($r['navigationCount'] ?? 0), $rows));
    // Per-repetition decomposition: preparation is everything before the
    // behavior under test starts; execution is behavior + assertion. Ratios
    // are computed per repetition, then aggregated — never ratio of medians.
    $perRepExecution = array_map(
        static fn (array $r): float => (float) ($r['behaviorMs'] ?? 0) + (float) ($r['assertionMs'] ?? 0),
        $rows,
    );
    $cell['executionMs'] = $median($perRepExecution);
    $perRepRatios = [];
    foreach ($rows as $i => $r) {
        if ($perRepExecution[$i] > 0) {
            $perRepRatios[] = (float) ($r['preparationMs'] ?? 0) / $perRepExecution[$i];
        }
    }
    $cell['preparationRatio'] = $perRepRatios === [] ? null : round($median($perRepRatios), 2);
    $cell['raw'] = $rows;
    $variants[$variant] = $cell;
}

$artifact = [
    'suite' => 'e2e-preparation',
    'generatedAt' => gmdate('c'),
    'environment' => ['php' => PHP_VERSION],
    'scenario' => 'a newly created order reference is visible in the customer rendered order history',
    'variants' => [
        'b1' => 'full navigation for everything: preconditions and screen under test reached by clicking through the rendered application',
        'b2' => 'direct navigation: same browser interactions, no click-through path',
        'b3' => 'HTTP-based preparation followed by browser interaction limited to the behavior under test',
        'b4' => 'HTTP-only verification; proves the data is in the HTML, nothing about DOM or interaction',
    ],
    'cells' => $variants,
];
@mkdir(dirname($out), 0777, true);
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDOUT, 'e2e-preparation report written to ' . $out . PHP_EOL);
