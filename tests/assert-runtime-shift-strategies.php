<?php

declare(strict_types=1);

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/runtime-shift-strategies.json';
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($artifact) || !is_array($artifact['cells'] ?? null)) {
    throw new RuntimeException('Invalid runtime-shift strategy artifact');
}
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
/** @var array<string,array<string,mixed>> $cells */
$cells = $artifact['cells'];
foreach (['s1', 's2', 's3', 's4', 's5', 's6'] as $strategy) {
    $assert(isset($cells[$strategy]), 'missing strategy ' . $strategy);
}
$requests = (int) $cells['s1']['requests'];
$assert((int) $cells['s1']['distinctApplicationIds'] === $requests, 's1 did not rebuild the application per request');
$assert((int) ($cells['s1']['structuralSums']['boot.applicationBuilds'] ?? 0) === $requests, 's1 boot count mismatch');
$assert((int) ($cells['s1']['structuralSums']['boot.servicesRebuilt'] ?? 0) === 7 * $requests, 's1 service rebuild count mismatch');
foreach (['s2', 's3', 's4', 's6'] as $strategy) {
    $assert((int) $cells[$strategy]['distinctApplicationIds'] === 1, $strategy . ' did not retain one application');
}
$assert((int) ($cells['s3']['structuralSums']['resets'] ?? 0) === $requests, 's3 did not reset once per request');
$assert((int) ($cells['s3']['structuralSums']['servicesReset'] ?? 0) === 4 * $requests, 's3 reset-service count mismatch');
$assert((int) $cells['s5']['distinctApplicationIds'] === $requests, 's5 did not rebuild the application per request');
$assert((int) ($cells['s5']['structuralSums']['connectionsCreated'] ?? 0) <= 1, 's5 did not reuse the worker-level connection');
$assert((int) ($cells['s5']['structuralSums']['resets'] ?? 0) === $requests, 's5 did not reset the retained connection once per request');
$assert((int) ($cells['s5']['structuralSums']['servicesReset'] ?? 0) === $requests, 's5 retained-resource reset count mismatch');
$assert((int) ($cells['s6']['structuralSums']['resets'] ?? 0) === $requests, 's6 did not reset once per request');
$assert((int) ($cells['s6']['structuralSums']['connectionsCreated'] ?? -1) === (int) ($cells['s1']['structuralSums']['connectionsCreated'] ?? -2), 's6 did not rotate connections at the rebuild boundary');
$assert((int) ($cells['s6']['structuralSums']['connectionsReleased'] ?? -1) === (int) ($cells['s6']['structuralSums']['connectionsCreated'] ?? -2), 's6 connection releases do not match creations');
$assert((int) ($cells['s4']['structuralSums']['temporaryAllocations'] ?? 0) > (int) ($cells['s3']['structuralSums']['temporaryAllocations'] ?? 0), 's4 did not pay the explicit context allocation cost');
$assert(str_contains((string) ($artifact['measurementModel'] ?? ''), 'never a valid strategy'), 'negative-control status is not explicit');
$sql = [];
foreach (['s1', 's3', 's4', 's5', 's6'] as $strategy) {
    $sql[$strategy] = (int) ($cells[$strategy]['structuralSums']['sqlStatements'] ?? -1);
}
$assert(count(array_unique($sql)) === 1, 'SQL shape differs across correct strategies: ' . json_encode($sql));
echo "runtime-shift strategy assertions passed\n";
