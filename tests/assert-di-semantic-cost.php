<?php

declare(strict_types=1);

/**
 * Structural assertions for the di-semantic-cost artifact: the measured
 * semantic differences between containers ARE the contract.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/di-semantic-cost.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || ($artifact['suite'] ?? null) !== 'di-semantic-cost') {
    fwrite(STDERR, 'invalid di-semantic-cost artifact' . PHP_EOL);
    exit(1);
}
$failures = [];

function ds(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$variants = $artifact['variants'] ?? [];
foreach (['kaly', 'phpdi', 'symfony'] as $variant) {
    $data = $variants[$variant] ?? null;
    ds(is_array($data), "$variant-present", $failures);
    if (!is_array($data)) {
        continue;
    }
    ds(!empty($data['rootClassOk']), "$variant-root-resolved", $failures);
    // Interface bindings, scalar parameters and factories all resolve: the
    // full object graph is constructed.
    ds(($data['instantiations'] ?? 0) >= 15, "$variant-full-graph-instantiated", $failures);
    // Shared root: resolving twice never rebuilds the shared graph.
    ds(!empty($data['sharedRootSameInstance']), "$variant-shared-root-identity", $failures);
    ds(($data['secondResolutionNewInstantiations'] ?? 1) === 0, "$variant-second-resolution-free", $failures);
}

// Transient semantics differ by design — each measured behavior is contractual:
// kaly-di fresh instances come from the Injector, Symfony rebuilds shared=false
// services, PHP-DI 7 shares even factory products (no transient concept).
ds(!empty($variants['kaly']['transientDistinctInstances']), 'kaly-injector-yields-fresh-instances', $failures);
ds(empty($variants['phpdi']['transientDistinctInstances']), 'phpdi-shares-factory-products', $failures);
ds(!empty($variants['symfony']['transientDistinctInstances']), 'symfony-shared-false-rebuilds', $failures);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . PHP_EOL);
    }
    exit(1);
}
echo 'di-semantic-cost assertions passed' . PHP_EOL;
