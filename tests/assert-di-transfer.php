<?php

declare(strict_types=1);

/**
 * Structural assertions for the di-transfer-cost artifact (Phase IV, C2
 * replay). Contracts are behavioral and count-based, never timing-based:
 *
 *  - cross-version equivalence: every container mode resolves exactly one
 *    instance per used service, shared by identity, with zero rebuilds on
 *    repeated resolution — kaly-di 0.7.1 and 0.8.0 must be indistinguishable
 *    on these guarantees;
 *  - laziness: unused registrations must never be autoloaded when eager
 *    assertions are disabled, and must be autoloaded when they are enabled
 *    (the diagnostic-policy difference is structural evidence, not prose);
 *  - environment honesty: OPcache state inside each measured child matches
 *    the environment the cell claims;
 *  - capability probe: eagerAssertions unsupported on 0.7.1, supported on
 *    0.8.0, and the unsupported case must surface explicitly.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/di-transfer-cost.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || !isset($artifact['cells'], $artifact['meta'])) {
    fwrite(STDERR, 'invalid di-transfer-cost artifact' . PHP_EOL);
    exit(1);
}
$failures = [];

function tr(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$cells = $artifact['cells'];
tr(is_array($cells) && count($cells) >= 4, 'matrix-has-cells', $failures);
if (!is_array($cells)) {
    $cells = [];
}

$modes = ['ref', 'default071', 'default080', 'noeager080'];
foreach ($cells as $key => $cell) {
    if (!is_array($cell)) {
        continue;
    }
    $size = (int) ($cell['size'] ?? 0);
    $unused = (int) ($cell['unusedRegistrations'] ?? 0);
    $env = (string) ($cell['environment'] ?? '');
    foreach ($modes as $mode) {
        $data = $cell['modes'][$mode] ?? null;
        tr(is_array($data), "$key-$mode-present", $failures);
        if (!is_array($data)) {
            continue;
        }

        // Cross-version behavioral equivalence: exact instantiation counts
        // and identity-based sharing in every mode, both revisions.
        tr(($data['distinctInstances'] ?? -1) === $size, "$key-$mode-distinct-equals-size", $failures);
        tr(($data['instantiations'] ?? -1) === $size, "$key-$mode-instantiations-equals-size", $failures);
        tr(($data['reuseSameInstance'] ?? false) === true, "$key-$mode-reuse-same-instance", $failures);
        tr(($data['reuseNewInstantiations'] ?? -1) === 0, "$key-$mode-reuse-no-new-instantiations", $failures);

        // Environment honesty: the OPcache state the cell claims is the state
        // the child actually observed.
        $opcache = $data['opcacheActive'] ?? null;
        if ($env === 'docker-opcache') {
            tr($opcache === true, "$key-$mode-opcache-active", $failures);
        } else {
            tr($opcache === false, "$key-$mode-opcache-inactive", $failures);
        }

        // Laziness contract: registration-time autoloading of unused services
        // is a diagnostic-policy behavior and must be visible in the counts.
        $autoloads = (int) ($data['autoloadCount'] ?? -1);
        if ($unused > 0 && $mode === 'noeager080') {
            tr($autoloads === $size, "$key-noeager-unused-never-autoloaded", $failures);
        }
        if ($unused > 0 && in_array($mode, ['default071', 'default080'], true) && (int) ($cell['assertions'] ?? 0) === 1) {
            tr($autoloads === $size + $unused, "$key-$mode-eager-autoloads-unused", $failures);
        }
    }

    // Equivalence across revisions: both default modes produce the same
    // structural outcome for the same graph.
    $d71 = $cell['modes']['default071'] ?? [];
    $d80 = $cell['modes']['default080'] ?? [];
    if ($d71 && $d80) {
        tr(
            ($d71['distinctInstances'] ?? -1) === ($d80['distinctInstances'] ?? -2),
            "$key-cross-version-distinct-equal",
            $failures
        );
        tr(
            ($d71['instantiations'] ?? -1) === ($d80['instantiations'] ?? -2),
            "$key-cross-version-instantiations-equal",
            $failures
        );
    }
}

// Capability probe: the diagnostic-policy difference is explicit evidence.
$probe = $artifact['meta']['eagerAssertionsSupport'] ?? [];
tr(($probe['071']['supportsEagerAssertions'] ?? true) === false, 'probe-071-no-eager-support', $failures);
tr(($probe['071']['noeagerUnsupported'] ?? false) === true, 'probe-071-unsupported-surfaces', $failures);
tr(($probe['080']['supportsEagerAssertions'] ?? false) === true, 'probe-080-eager-support', $failures);
tr(($probe['080']['noeagerUnsupported'] ?? true) === false, 'probe-080-noeager-runs', $failures);

// Version pinning: the measured revisions are the pinned ones.
$revs = $artifact['meta']['kalyDiRevisions'] ?? [];
tr(($revs['0.7.1'] ?? '') === 'aa6e088bb3eb7cde6bff104415e7b05375629f57', 'pin-071', $failures);
tr(($revs['0.8.0'] ?? '') === '04434e385b51e4d97b5486ae67ccaf833b3276cc', 'pin-080', $failures);

if ($failures !== []) {
    fwrite(STDERR, 'di-transfer structural failures: ' . implode(', ', array_unique($failures)) . PHP_EOL);
    exit(1);
}
echo 'di-transfer structural contracts hold (' . count($cells) . " cells)\n";
