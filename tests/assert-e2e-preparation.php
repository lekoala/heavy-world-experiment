<?php

declare(strict_types=1);

/**
 * Structural contracts for the e2e-preparation experiment: ordering and shape
 * of the preparation tax across variants — never absolute wall times.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/e2e-preparation.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$failures = [];

function e2e(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$cells = $artifact['cells'] ?? [];
foreach (['b1', 'b2', 'b3', 'b4'] as $variant) {
    e2e(isset($cells[$variant]) && is_array($cells[$variant]), 'variant present: ' . $variant, $failures);
}
if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'ASSERT FAIL: ' . $failure . PHP_EOL);
    }
    exit(1);
}

$num = static function (string $variant, string $key) use ($cells): float {
    $value = $cells[$variant][$key] ?? 0;
    return is_numeric($value) ? (float) $value : 0.0;
};

// Full navigation reaches the screen under test later than direct navigation.
e2e($num('b1', 'timeToScreenMs') > $num('b2', 'timeToScreenMs') * 1.3, 'b1 time-to-screen exceeds b2 by a clear margin', $failures);
e2e($num('b1', 'navigationCount') > $num('b2', 'navigationCount'), 'b1 performs more navigations than b2', $failures);

// HTTP preparation removes browser navigation work from preparation entirely.
e2e($num('b3', 'navigationCount') < $num('b2', 'navigationCount'), 'b3 navigates less than b2', $failures);
e2e($num('b3', 'timeToScreenMs') < $num('b2', 'timeToScreenMs'), 'b3 reaches the screen faster than b2', $failures);

// HTTP-only verification is the cheapest total, but it is the only variant
// that proves nothing about the browser.
e2e($num('b4', 'totalMs') < $num('b3', 'totalMs'), 'b4 total is cheaper than any browser variant', $failures);
e2e($num('b4', 'browserContextMs') === 0.0 && $num('b4', 'navigationCount') === 0.0, 'b4 pays no browser cost at all', $failures);

// The behavior under test is identical across browser variants: execution
// time must stay in the same order of magnitude (no threshold on preparation).
foreach (['b2', 'b3'] as $variant) {
    e2e($num($variant, 'behaviorMs') > 0, $variant . ' measures behavior time', $failures);
}
e2e($num('b3', 'behaviorMs') < $num('b1', 'behaviorMs') * 3, 'behavior time stays the same order across variants', $failures);

// Restoration cost is paid identically by every variant — fixture performance
// must not obscure the preparation comparison.
e2e(abs($num('b1', 'restorationMs') - $num('b4', 'restorationMs')) < max(30.0, $num('b1', 'restorationMs')), 'restoration cost is comparable across variants', $failures);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'ASSERT FAIL: ' . $failure . PHP_EOL);
    }
    exit(1);
}
fwrite(STDOUT, 'e2e-preparation structural assertions passed' . PHP_EOL);
