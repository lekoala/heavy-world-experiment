<?php

declare(strict_types=1);

/**
 * Structural contracts for the infrastructure-sensitivity experiment. These
 * assertions pin the sensitivity ORDERING and the reproducibility of the
 * mechanism — never absolute wall times, which are environment-dependent.
 */

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/infra-sensitivity.json';
if (!is_file($path)) {
    fwrite(STDERR, 'missing artifact: ' . $path . PHP_EOL);
    exit(2);
}
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact)) {
    fwrite(STDERR, 'invalid infra-sensitivity artifact' . PHP_EOL);
    exit(1);
}
$failures = [];

function isv(bool $condition, string $name, array &$failures): void
{
    if (!$condition) {
        $failures[] = $name;
    }
}

$levels = [];
$levelList = $artifact['levels'] ?? [];
if (is_array($levelList)) {
    foreach ($levelList as $level) {
        if (is_array($level) && isset($level['label']) && is_string($level['label'])) {
            $levels[$level['label']] = $level;
        }
    }
}
foreach (['baseline-direct', 'proxy-0ms', 'proxy-0.5ms', 'proxy-1ms', 'proxy-2ms', 'proxy-5ms'] as $expected) {
    isv(isset($levels[$expected]), 'latency level present: ' . $expected, $failures);
}
if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'ASSERT FAIL: ' . $failure . PHP_EOL);
    }
    exit(1);
}

// The mechanism must produce strictly increasing measured round-trip latencies
// across the non-zero proxied levels — levels that cannot be reproduced
// reliably would invalidate the comparison.
$previous = 0.0;
foreach (['proxy-0ms', 'proxy-0.5ms', 'proxy-1ms', 'proxy-2ms', 'proxy-5ms'] as $label) {
    $rtt = isnum($levels[$label], 'operationCost.pdoReusedPrepareMedianMs');
    isv($rtt > $previous, 'measured round trip strictly increases at ' . $label . ' (' . $rtt . ' vs ' . $previous . ')', $failures);
    $previous = $rtt;
}

// Query counts are latency-independent and match the P2 shapes.
foreach ($levels as $label => $level) {
    isv((int) isnum($level, 'workloads.q0.queryCount') === 4, 'q0 query count is constant at 4 under ' . $label, $failures);
    isv(isnum($level, 'workloads.q1.queryCount') > 20, 'q1 query count is linear-large under ' . $label, $failures);
    isv(isnum($level, 'workloads.q4.queryCount') >= 4 && isnum($level, 'workloads.q4.queryCount') < 20, 'q4 query count stays batched-small under ' . $label, $failures);
}

// Sensitivity ordering: at the highest latency the linear N+1 variant must be
// far slower than the constant-count variant, while at the baseline the
// difference is small. No absolute thresholds — ratios only, and only the
// ordering relative to the baseline ratio.
$baseline = $levels['baseline-direct']['workloads'];
$high = $levels['proxy-2ms']['workloads'];
$baselineRatio = isnum($baseline, 'q1.wallMedianMs') / max(0.001, isnum($baseline, 'q0.wallMedianMs'));
$highRatio = isnum($high, 'q1.wallMedianMs') / max(0.001, isnum($high, 'q0.wallMedianMs'));
isv($highRatio > $baselineRatio * 1.5, 'q1/q0 wall-time ratio widens with latency (' . round($baselineRatio, 2) . ' baseline vs ' . round($highRatio, 2) . ' at proxy-2ms)', $failures);

// q4 batched loading must stay close to q0 under latency: batching, not just
// constant counts, is the structural protection.
$q4highRatio = isnum($high, 'q4.wallMedianMs') / max(0.001, isnum($high, 'q0.wallMedianMs'));
isv($q4highRatio < $highRatio / 3, 'q4 stays much closer to q0 than q1 under latency', $failures);

// Chunk attribution sanity: the N+1 workload must relay far more chunks per
// connection than the constant-count one, and no workload connection may
// carry fewer chunks than the empty connection control.
$chunksHigh = $levels['proxy-1ms']['workloads'] ?? [];
isv(isnum($levels['proxy-1ms'], 'workloads.q1.proxyChunksMedian') > isnum($levels['proxy-1ms'], 'workloads.q0.proxyChunksMedian') * 3, 'q1 connection relays far more chunks than q0', $failures);
isv(isnum($levels['proxy-1ms'], 'emptyConnectionChunks') > 0, 'empty connection chunk control measured', $failures);
isv(isnum($levels['proxy-1ms'], 'workloads.q0.proxyChunksMedian') >= isnum($levels['proxy-1ms'], 'emptyConnectionChunks'), 'q0 connection chunks are at least the empty-connection cost', $failures);
foreach (['q0', 'q1', 'q4'] as $variantName) {
    isv(($levels['proxy-1ms']['workloads'][$variantName]['chunkMeasurementsComplete'] ?? null) === true, 'every ' . $variantName . ' repetition has exactly one chunk measurement', $failures);
}

// Mechanism validation: the echo probe through the proxy must cost
// approximately 2 x nominal one-way more than the direct echo.
$mv = $artifact['mechanismValidation'] ?? [];
isv(isnum($mv, 'echoProxiedMedianMs') > isnum($mv, 'echoDirectMedianMs') + 1.5 && isnum($mv, 'echoProxiedMedianMs') < isnum($mv, 'echoDirectMedianMs') + 4.0, 'echo validation: proxied round trip within expectation for nominal 1ms one-way', $failures);

// Protocol evidence: the reused prepared statement must cost measurably less
// per execution than a freshly prepared one under latency — statement count
// is not round-trip count.
isv(isnum($levels['proxy-2ms'], 'operationCost.pdoReusedPrepareMedianMs') < isnum($levels['proxy-2ms'], 'operationCost.pdoFreshPrepareMedianMs') * 0.8, 'reused prepared statement is cheaper than fresh prepare+execute under latency', $failures);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'ASSERT FAIL: ' . $failure . PHP_EOL);
    }
    exit(1);
}
fwrite(STDOUT, 'infra-sensitivity structural assertions passed' . PHP_EOL);

function isnum(array $values, string $path): float
{
    $current = $values;
    foreach (explode('.', $path) as $segment) {
        if (!is_array($current) || !array_key_exists($segment, $current)) {
            return 0.0;
        }
        $current = $current[$segment];
    }
    return is_numeric($current) ? (float) $current : 0.0;
}
