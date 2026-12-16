<?php

declare(strict_types=1);

/**
 * Structural assertions for the memoization-cost artifact. Count-based
 * invariants only: no wall-clock thresholds, no ratios.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/memoization-cost.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || ($artifact['suite'] ?? null) !== 'memoization-cost') {
    fwrite(STDERR, 'invalid memoization-cost artifact' . PHP_EOL);
    exit(1);
}
$failures = [];

function mc(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$cint = static function (mixed $value): int {
    return is_numeric($value) ? (int) $value : -1;
};

$scales = array_map('intval', is_array($artifact['scales'] ?? null) ? $artifact['scales'] : []);
$variants = ['m0', 'm1', 'm2', 'm3', 'm4plain', 'm4memo'];

// Index cells by variant/scale, defensively.
$cells = [];
$cellList = $artifact['cells'] ?? [];
if (is_array($cellList)) {
    foreach ($cellList as $cell) {
        if (is_array($cell) && isset($cell['variant'], $cell['scale']) && is_string($cell['variant']) && is_numeric($cell['scale'])) {
            $cells[$cell['variant']][(int) $cell['scale']] = $cell;
        }
    }
}

$callOf = static function (array $cell, string $position): array {
    $calls = $cell['calls'] ?? [];
    if (is_array($calls)) {
        foreach ($calls as $c) {
            if (is_array($c) && ($c['position'] ?? null) === $position) {
                return $c;
            }
        }
    }
    return [];
};
$demandOf = static function (array $call) use ($cint): int {
    return $cint($call['demand']['total'] ?? null);
};
$sqlOf = static function (array $call) use ($cint): int {
    return $cint($call['sql']['queryCount'] ?? null);
};
$memoOf = static function (array $call, string $key) use ($cint): int {
    return $cint($call['memo'][$key] ?? null);
};
$shapeSignature = static function (array $call) use ($cint): string {
    $parts = [];
    $shapes = $call['sql']['shapes'] ?? [];
    if (is_array($shapes)) {
        foreach ($shapes as $shape) {
            if (is_array($shape)) {
                $parts[] = (string) ($shape['sql'] ?? '') . '#' . $cint($shape['executions'] ?? null);
            }
        }
    }
    sort($parts);
    return implode('|', $parts);
};

// Matrix completeness: no silently missing cell.
foreach ($variants as $variant) {
    foreach ($scales as $scale) {
        mc(isset($cells[$variant][$scale]), 'missing cell ' . $variant . ' x' . $scale, $failures);
    }
}

// Correctness: identical observable results across variants.
$correctnessList = $artifact['correctness'] ?? [];
mc(is_array($correctnessList) && $correctnessList !== [], 'correctness matrix present', $failures);
foreach ($scales as $scale) {
    mc(isset($correctnessList[$scale]) || isset($correctnessList[(string) $scale]), 'correctness evidence required at scale ' . $scale, $failures);
}
if (is_array($correctnessList)) {
    foreach ($correctnessList as $scale => $result) {
        mc(is_array($result) && ($result['identical'] ?? false) === true, 'correctness identical at scale ' . $scale, $failures);
    }
}

// Warm invocation results must be identical to cold results inside every cell.
if (is_array($cellList)) {
    foreach ($cellList as $cell) {
        if (is_array($cell) && isset($cell['variant'], $cell['scale'])) {
            mc(($cell['warmResultIdentical'] ?? false) === true, 'warm result identical: ' . $cell['variant'] . ' x' . $cell['scale'], $failures);
        }
    }
}

// Cardinality probe: entries grow with distinct keys, not demand volume.
$probe = $artifact['cardinalityProbe'] ?? [];
mc(is_array($probe) && $cint($probe['entries'] ?? null) === $cint($probe['distinctCustomers'] ?? null), 'cardinality probe: entries equal distinct customers', $failures);
mc(is_array($probe) && $cint($probe['hits'] ?? null) === $cint($probe['distinctCustomers'] ?? null), 'cardinality probe: one hit per repeated distinct customer', $failures);

foreach ($scales as $scale) {
    if (!isset($cells['m0'][$scale], $cells['m1'][$scale], $cells['m2'][$scale], $cells['m3'][$scale], $cells['m4plain'][$scale], $cells['m4memo'][$scale])) {
        continue;
    }
    $m1cold = $callOf($cells['m1'][$scale], 'cold');
    $m2cold = $callOf($cells['m2'][$scale], 'cold');

    // Same redundant implementation shape: memoization must not change demand.
    mc($demandOf($m1cold) === $demandOf($m2cold), 'scale ' . $scale . ': m1/m2 cold demand identical shape', $failures);

    // Core evidence: SQL-level observation cannot distinguish the memoized
    // redundant implementation from the efficient ones.
    $sqlM0 = $sqlOf($callOf($cells['m0'][$scale], 'cold'));
    $sqlM2 = $sqlOf($m2cold);
    $sqlM3 = $sqlOf($callOf($cells['m3'][$scale], 'cold'));
    mc($sqlM2 === $sqlM0, 'scale ' . $scale . ': m2 cold sql equals m0 — memoization hides demand from SQL', $failures);
    mc($sqlM3 === $sqlM0, 'scale ' . $scale . ': m3 cold sql equals m0', $failures);

    // Shape-level concealment: not only counts but the executed SQL shapes
    // and their multiplicities are indistinguishable.
    mc($shapeSignature($callOf($cells['m2'][$scale], 'cold')) === $shapeSignature($callOf($cells['m0'][$scale], 'cold')), 'scale ' . $scale . ': m2/m0 cold shape signature identical', $failures);
    mc($shapeSignature($callOf($cells['m3'][$scale], 'cold')) === $shapeSignature($callOf($cells['m0'][$scale], 'cold')), 'scale ' . $scale . ': m3/m0 cold shape signature identical', $failures);

    // Demand-level observation can distinguish them whenever redundancy exists.
    $demandM2 = $demandOf($m2cold);
    $demandM0 = $demandOf($callOf($cells['m0'][$scale], 'cold'));
    if ($scale > 1) {
        mc($demandM2 > $demandM0, 'scale ' . $scale . ': m2 demand exceeds m0', $failures);
        mc($demandM2 - $demandM0 === $scale, 'scale ' . $scale . ': demand gap equals the order count', $failures);
    }

    // Unmemoized redundant implementation: every demand reaches the database.
    mc($sqlOf($m1cold) === $demandOf($m1cold), 'scale ' . $scale . ': m1 sql equals demand without memoization', $failures);

    // Memo conservation: lookups split exactly into hits and misses.
    foreach (['m2', 'm4memo'] as $memoVariant) {
        foreach (['cold', 'repeated'] as $position) {
            $c = $callOf($cells[$memoVariant][$scale], $position);
            mc($memoOf($c, 'hits') + $memoOf($c, 'misses') === $memoOf($c, 'lookups'), 'scale ' . $scale . ' ' . $memoVariant . '/' . $position . ': memo conservation', $failures);
        }
    }

    // Warm repetition inside one scope: memoized SQL decreases, unmemoized does not.
    $m2warmSql = $sqlOf($callOf($cells['m2'][$scale], 'repeated'));
    mc($m2warmSql < $sqlM2 && $m2warmSql >= 0, 'scale ' . $scale . ': memoized warm repetition reduces sql', $failures);
    $m1warmSql = $sqlOf($callOf($cells['m1'][$scale], 'repeated'));
    mc($m1warmSql === $sqlOf($m1cold), 'scale ' . $scale . ': unmemoized repetition does not reduce sql', $failures);

    // Entries are bounded by key cardinality, not by demand volume.
    mc($cint($cells['m2'][$scale]['entriesRetained'] ?? 99) <= 1, 'scale ' . $scale . ': m2 entries bounded by distinct keys', $failures);
    mc($cint($cells['m4memo'][$scale]['entriesRetained'] ?? 99) <= 1, 'scale ' . $scale . ': m4memo entries bounded by distinct keys', $failures);

    // Legitimate composition: memoization absorbs cross-consumer redundancy
    // without touching the consumers, and the plain composition is honest.
    $m4plainCold = $callOf($cells['m4plain'][$scale], 'cold');
    mc($sqlOf($m4plainCold) === $demandOf($m4plainCold), 'scale ' . $scale . ': m4plain sql equals demand', $failures);
    mc($sqlOf($callOf($cells['m4memo'][$scale], 'cold')) === $sqlM0, 'scale ' . $scale . ': m4memo cold sql equals m0', $failures);
    mc($demandOf($callOf($cells['m4memo'][$scale], 'cold')) === $demandOf($m4plainCold), 'scale ' . $scale . ': m4 memoization does not change legitimate demand', $failures);
}

// Demand growth shape: m1 grows with scale, m0 stays constant.
$m0demands = [];
$m1demands = [];
foreach ($scales as $scale) {
    if (isset($cells['m0'][$scale], $cells['m1'][$scale])) {
        $m0demands[] = $demandOf($callOf($cells['m0'][$scale], 'cold'));
        $m1demands[] = $demandOf($callOf($cells['m1'][$scale], 'cold'));
    }
}
mc(count(array_unique($m0demands)) === 1, 'm0 demand constant across scales', $failures);
for ($i = 1; $i < count($m1demands); $i++) {
    mc($m1demands[$i] > $m1demands[$i - 1], 'm1 demand grows with scale', $failures);
}

if ($failures !== []) {
    fwrite(STDERR, 'memoization-cost assertions failed:' . PHP_EOL . ' - ' . implode(PHP_EOL . ' - ', $failures) . PHP_EOL);
    exit(1);
}
echo 'memoization-cost assertions passed' . PHP_EOL;
