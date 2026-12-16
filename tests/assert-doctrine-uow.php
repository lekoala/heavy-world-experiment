<?php

declare(strict_types=1);

/**
 * Structural assertions for the Doctrine unit-of-work artifacts. These check
 * guarantees and control-statement shapes, never wall-clock thresholds.
 */

$root = dirname(__DIR__);
$correctnessPath = $root . '/benchmarks/results/doctrine-uow-correctness.json';
$benchmarkPath = $root . '/benchmarks/results/doctrine-uow-benchmark.json';
$failures = [];

foreach ([$correctnessPath, $benchmarkPath] as $path) {
    if (!is_file($path)) {
        fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
        exit(2);
    }
}
$correctness = json_decode((string) file_get_contents($correctnessPath), true, 512, JSON_THROW_ON_ERROR);
$benchmark = json_decode((string) file_get_contents($benchmarkPath), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($correctness) || !is_array($benchmark)) {
    fwrite(STDERR, 'invalid doctrine-uow artifacts' . PHP_EOL);
    exit(1);
}

/** @param list<string> $path */
function dp(array $data, array $path): mixed
{
    $current = $data;
    foreach ($path as $part) {
        if (!is_array($current) || !array_key_exists($part, $current)) {
            return null;
        }
        $current = $current[$part];
    }
    return $current;
}

function dnum(mixed $value): float
{
    return is_numeric($value) ? (float) $value : -1.0;
}

function dbool(mixed $value): bool
{
    return $value === true;
}

function dcheck(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

/** @return array<string,int> */
function dshape(mixed $categories): array
{
    $shape = [];
    if (is_array($categories)) {
        foreach ($categories as $key => $count) {
            if (is_string($key) && is_int($count)) {
                $shape[$key] = $count;
            }
        }
    }
    return $shape;
}

// 1. Equivalence across corrective variants.
dcheck(dbool(dp($correctness, ['probes', 'equivalence', 'identical'])), 'workflow digests diverge across variants', $failures);

// 2. Control shapes per placement.
$shapes = [];
foreach (['d1', 'd2', 'd3', 'd4', 'd5'] as $variant) {
    $shapes[$variant] = dshape(dp($correctness, ['probes', 'equivalence', 'variants', $variant, 'operations', 'place-1', 'categories']));
}
dcheck($shapes['d1'] === ['BEGIN' => 1, 'COMMIT' => 1], 'd1 single flush must issue exactly BEGIN+COMMIT', $failures);
dcheck($shapes['d5'] === ['BEGIN' => 1, 'COMMIT' => 1], 'd5 must keep the minimal d1 control shape', $failures);
foreach (['d2', 'd4'] as $variant) {
    dcheck(($shapes[$variant]['SAVEPOINT'] ?? 0) === 1 && ($shapes[$variant]['RELEASE SAVEPOINT'] ?? 0) === 1, $variant . ' must show exactly one savepoint pair around the inner flush', $failures);
}
dcheck(($shapes['d3']['SAVEPOINT'] ?? 0) >= 3, 'd3 nested services must multiply savepoints', $failures);

// 3. Flush without changes.
dcheck(dnum(dp($correctness, ['probes', 'flush-no-changes', 'control', 'controlCount'])) === 0.0, 'flush without changes must emit zero transaction control', $failures);

// 4. Business validation failure mid-placement.
foreach (['d1', 'd2', 'd3', 'd4', 'd5'] as $variant) {
    dcheck(dnum(dp($correctness, ['probes', 'business-validation-failure', $variant, 'reservedTotal'])) === 1.0, $variant . ' must fully undo or avoid the reservation on validation failure', $failures);
    dcheck(dnum(dp($correctness, ['probes', 'business-validation-failure', $variant, 'ordersRows'])) === 0.0, $variant . ' must not persist an order on validation failure', $failures);
}
dcheck(dnum(dp($correctness, ['probes', 'business-validation-failure', 'd6', 'reservedTotal'])) === 2.0, 'd6 negative control must leak the immediate reservation', $failures);
dcheck(dbool(dp($correctness, ['probes', 'business-validation-failure', 'd1', 'emOpen'])), 'd1 must leave the EntityManager open after a pre-flush failure', $failures);
dcheck(dnum(dp($correctness, ['probes', 'business-validation-failure', 'd1', 'pendingInsertions'])) >= 1.0, 'd1 must leave a dirty unit of work after a pre-flush failure', $failures);
dcheck(!dbool(dp($correctness, ['probes', 'business-validation-failure', 'd5', 'emOpen'])), 'd5 must close the EntityManager on a business failure', $failures);
dcheck(!dbool(dp($correctness, ['probes', 'business-validation-failure', 'd2', 'emOpen'])), 'd2 must close the EntityManager on failure inside wrapInTransaction', $failures);

// 5. Flush-time duplicate reference.
foreach (['d1', 'd2', 'd4', 'd5'] as $variant) {
    dcheck(!dbool(dp($correctness, ['probes', 'flush-time-duplicate-reference', $variant, 'emOpen'])), $variant . ' must close the EntityManager after a flush failure', $failures);
    dcheck(dnum(dp($correctness, ['probes', 'flush-time-duplicate-reference', $variant, 'reservedTotal'])) === 1.0, $variant . ' must not leak stock on flush failure', $failures);
}
dcheck(dnum(dp($correctness, ['probes', 'flush-time-duplicate-reference', 'd6', 'reservedTotal'])) === 2.0, 'd6 negative control must leak stock on flush failure', $failures);

// 6. Race evidence.
dcheck(dbool(dp($correctness, ['probes', 'naive-lost-update', 'lostReservation'])), 'naive read-modify-write must lose one reservation', $failures);
dcheck(!dbool(dp($correctness, ['probes', 'conditional-accounting', 'lostReservation'])), 'conditional writes must account for every reservation', $failures);

// 7. Benchmark structure.
$cells = dp($benchmark, ['cells']);
$byVariant = [];
if (is_array($cells)) {
    foreach ($cells as $cell) {
        if (!is_array($cell)) {
            continue;
        }
        $variant = dp($cell, ['variant']);
        $profile = dp($cell, ['profile']);
        if (is_string($variant) && is_string($profile)) {
            $byVariant[$variant][$profile] = $cell;
        }
    }
}
foreach (['d1', 'd2', 'd3', 'd4', 'd5', 'd6'] as $variant) {
    dcheck(isset($byVariant[$variant]), 'benchmark missing variant ' . $variant, $failures);
    foreach ($byVariant[$variant] ?? [] as $profile => $cell) {
        dcheck(dnum(dp($cell, ['samples'])) >= dnum(dp($cell, ['operations'])), $variant . '/' . $profile . ' has too few samples', $failures);
        dcheck(dnum(dp($cell, ['medianControlCount'])) >= 1.0, $variant . '/' . $profile . ' must measure control per operation', $failures);
    }
}
foreach ($byVariant['d1'] ?? [] as $profile => $cell) {
    dcheck(dnum(dp($cell, ['medianControlCount'])) === 2.0, 'd1/' . $profile . ' must use exactly 2 control statements per order', $failures);
}
foreach ($byVariant['d5'] ?? [] as $profile => $cell) {
    dcheck(dnum(dp($cell, ['medianControlCount'])) === 2.0, 'd5/' . $profile . ' must use exactly 2 control statements per order', $failures);
}
foreach ($byVariant['d3'] ?? [] as $profile => $cell) {
    $d2 = $byVariant['d2'][$profile] ?? null;
    if (is_array($d2)) {
        dcheck(dnum(dp($cell, ['medianControlCount'])) > dnum(dp($d2, ['medianControlCount'])), 'd3/' . $profile . ' must cost more control statements than d2', $failures);
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'ASSERT FAIL: ' . $failure . PHP_EOL);
    }
    exit(1);
}
fwrite(STDOUT, 'doctrine-uow structural assertions passed' . PHP_EOL);
