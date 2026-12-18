<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$path = $argv[1] ?? $root . '/benchmarks/results/runtime-shift-matrix.json';
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

if (!is_array($artifact)) {
    throw new RuntimeException('Invalid matrix artifact');
}
$cells = [];
$cellList = $artifact['cells'] ?? [];
if (!is_array($cellList)) {
    throw new RuntimeException('Invalid matrix cell list');
}
foreach ($cellList as $cell) {
    if (is_array($cell) && is_string($cell['runtime'] ?? null)) {
        $cells[$cell['runtime']] = $cell;
    }
}
foreach (['r1', 'r2', 'r3', 'r4', 'r5', 'r6', 'r7', 'r8'] as $runtime) {
    $assert(isset($cells[$runtime]), 'missing runtime cell ' . $runtime);
    $assert(($cells[$runtime]['requestCount'] ?? 0) > 0, $runtime . ' has no requests');
}

$requests = (int) $cells['r1']['requestCount'];
foreach (['r1', 'r2'] as $runtime) {
    $assert((int) ($cells[$runtime]['structuralSums']['boot.applicationBuilds'] ?? 0) === $requests, $runtime . ' did not rebuild PHP request state per request');
    $assert((int) ($cells[$runtime]['structuralSums']['resets'] ?? 0) === $requests, $runtime . ' did not run the explicit reset path');
    $assert(count($cells[$runtime]['workerPids']) === 1, $runtime . ' did not use one initial worker');
}
$assert((int) ($cells['r3']['structuralSums']['boot.applicationBuilds'] ?? 0) === $requests, 'r3 did not rebuild the application per request inside the worker');
$assert(count($cells['r3']['workerPids']) === 1, 'r3 did not keep one worker process');
$assert(count($cells['r3']['applicationIds']) === $requests, 'r3 application identity did not change per request');

foreach (['r4', 'r6'] as $runtime) {
    // The runtime-readiness request may already have constructed the hot
    // application, so application identity across measured requests is the
    // amortization proof rather than a build count inside the measured subset.
    $assert((int) ($cells[$runtime]['structuralSums']['boot.applicationBuilds'] ?? 0) <= 1, $runtime . ' rebuilt the application during measured requests');
    $assert((int) ($cells[$runtime]['structuralSums']['resets'] ?? 0) === $requests, $runtime . ' did not reset once per request');
    $assert(count($cells[$runtime]['workerPids']) === 1, $runtime . ' did not keep one worker process');
    $assert(count($cells[$runtime]['workerBootIds'] ?? []) === 1, $runtime . ' worker boot identity changed');
    $assert((int) ($cells[$runtime]['workerRestartCount'] ?? 1) === 0, $runtime . ' restarted during measured requests');
    $assert(count($cells[$runtime]['applicationIds']) === 1, $runtime . ' did not keep one application');
}
$assert((int) ($cells['r5']['structuralSums']['boot.applicationBuilds'] ?? 0) === $requests, 'r5 did not reconstruct the worker/application per request');
$assert(count($cells['r5']['workerPids']) === $requests, 'r5 max_jobs=1 did not recycle the worker process per request');

// FrankenPHP resource-lifetime decomposition: r3=A (application and
// connection rebuilt), r7=B (application rebuilt, connection reused), r8=C
// (application persistent, connection rotated), r4=D (both persistent).
$assert((int) ($cells['r7']['structuralSums']['boot.applicationBuilds'] ?? 0) === $requests, 'r7 did not rebuild the application per request');
$assert(count($cells['r7']['applicationIds']) === $requests, 'r7 application identity did not change per request');
$assert(count($cells['r7']['workerBootIds'] ?? []) === 1, 'r7 worker boot identity changed');
$assert((int) ($cells['r7']['structuralSums']['connectionsCreated'] ?? 0) <= 1, 'r7 did not reuse the worker-lifetime connection');
$assert((int) ($cells['r7']['structuralSums']['connectionsReused'] ?? 0) > 0, 'r7 has no connection reuse evidence');
$assert((int) ($cells['r7']['structuralSums']['resets'] ?? 0) === $requests, 'r7 did not reset the retained connection once per request');
$assert((int) ($cells['r7']['structuralSums']['servicesReset'] ?? 0) === $requests, 'r7 retained-resource reset count mismatch');
$assert(count($cells['r8']['applicationIds']) === 1, 'r8 did not retain one application');
$assert((int) ($cells['r8']['structuralSums']['resets'] ?? 0) === $requests, 'r8 did not reset once per request');
$assert((int) ($cells['r8']['structuralSums']['connectionsCreated'] ?? -1) === (int) ($cells['r3']['structuralSums']['connectionsCreated'] ?? -2), 'r8 did not rotate connections at the same boundary as r3');
$assert((int) ($cells['r8']['structuralSums']['connectionsReleased'] ?? -1) === (int) ($cells['r8']['structuralSums']['connectionsCreated'] ?? -2), 'r8 connection releases do not match creations');

$sqlByRuntime = [];
foreach ($cells as $runtime => $cell) {
    $sqlByRuntime[$runtime] = (int) ($cell['structuralSums']['sqlStatements'] ?? -1);
}
$assert(count(array_unique($sqlByRuntime)) === 1, 'SQL work differs between runtimes: ' . json_encode($sqlByRuntime));

foreach ($cells as $runtime => $cell) {
    $responses = $cell['responses'] ?? null;
    if (!is_array($responses)) {
        throw new RuntimeException($runtime . ' responses are not a list');
    }
    foreach ($responses as $response) {
        if (!is_array($response) || !is_string($response['workload'] ?? null)) {
            throw new RuntimeException($runtime . ' has an invalid response row');
        }
        // The HTTP transport status is intentionally not exposed by the client;
        // application payload errors identify W5. Other workloads must not error.
        $body = $response['body'] ?? [];
        if (!is_array($body)) {
            throw new RuntimeException($runtime . ' has an invalid response body');
        }
        $runtimeConfiguration = $body['runtimeConfiguration'] ?? null;
        if (!is_array($runtimeConfiguration)) {
            throw new RuntimeException($runtime . ' response lacks runtime configuration evidence');
        }
        $assert(($runtimeConfiguration['zendAssertions'] ?? null) === '-1', $runtime . ' assertions are not disabled');
        $assert(($runtimeConfiguration['opcacheJit'] ?? null) === 'disable', $runtime . ' JIT is not disabled');
        $assert(($runtimeConfiguration['opcacheStatusAvailable'] ?? false) === true, $runtime . ' OPcache status is unavailable');
        if (in_array($runtime, ['r5', 'r6'], true)) {
            $assert(($runtimeConfiguration['opcacheEnableCli'] ?? null) === '1', $runtime . ' CLI OPcache is not enabled');
        } else {
            $assert(($runtimeConfiguration['opcacheEnable'] ?? null) === '1', $runtime . ' server OPcache is not enabled');
        }
        if ($response['workload'] !== 'w5') {
            $assert(!isset($body['error']), $runtime . ' workload ' . $response['workload'] . ' returned an application error');
        } else {
            $assert(isset($body['error']), $runtime . ' w5 did not exercise the application exception');
        }
    }
}

echo "runtime-shift matrix assertions passed\n";
