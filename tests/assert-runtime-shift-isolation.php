<?php

declare(strict_types=1);

$path = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/runtime-shift-isolation.json';
$artifact = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

if (!is_array($artifact)) {
    throw new RuntimeException('Invalid isolation artifact');
}
$cells = [];
$cellList = $artifact['cells'] ?? [];
if (!is_array($cellList)) {
    throw new RuntimeException('Invalid isolation cell list');
}
foreach ($cellList as $cell) {
    if (is_array($cell) && is_string($cell['strategy'] ?? null)) {
        $cells[$cell['strategy']] = $cell;
    }
}
foreach (['s1', 's2', 's3', 's4'] as $strategy) {
    $assert(isset($cells[$strategy]), 'missing strategy cell ' . $strategy);
    $assert(($cells[$strategy]['sameWorkerProof'] ?? false) === true, $strategy . ' did not prove same-worker sequencing');
    $assert(is_int($cells[$strategy]['memoryEvidence']['phpUsedGrowthBytes'] ?? null), $strategy . ' lacks PHP memory-growth evidence');
    $assert(is_int($cells[$strategy]['memoryEvidence']['rssGrowthBytes'] ?? null), $strategy . ' lacks RSS memory-growth evidence');
}
foreach (['s1', 's3', 's4'] as $strategy) {
    $assert(($cells[$strategy]['correct'] ?? false) === true, $strategy . ' failed isolation correctness: ' . implode(',', $cells[$strategy]['violations'] ?? []));
    $assert((int) ($cells[$strategy]['postgresState']['externallyCommittedRows'] ?? -1) === 0, $strategy . ' committed the mutation that precedes the business exception');
}
$assert(isset($cells['s2']['postgresState']['externallyCommittedRows']), 'negative control lacks independent PostgreSQL state evidence');
$assert(($cells['s2']['correct'] ?? true) === false, 'negative control incorrectly passed');
$assert(($cells['s2']['negativeControlFailedAsExpected'] ?? false) === true, 'negative control did not demonstrate state leakage');
$negativeMechanisms = $cells['s2']['negativeMechanismEvidence'] ?? [];
foreach (['identityLeak', 'permissionLeak', 'cacheLeak', 'eventAccumulation', 'callbackRetention', 'staticStateRetention', 'transactionLeftOpen', 'uncommittedWriteInvisibleExternally'] as $mechanism) {
    $assert(($negativeMechanisms[$mechanism] ?? false) === true, 'negative control lacks independent evidence for ' . $mechanism);
}
$assert(($cells['s3']['mechanismModes']['callbacks'] ?? null) === 'created-and-reset', 's3 does not prove callback cleanup');
$assert(($cells['s3']['mechanismModes']['staticState'] ?? null) === 'created-and-reset', 's3 does not prove static-state cleanup');
$assert(count($cells['s1']['applicationIds']) === 5, 's1 did not rebuild the application for every request');
$assert(count($cells['s3']['applicationIds']) === 1 && count($cells['s4']['applicationIds']) === 1, 'persistent strategies did not reuse one application');
$assert(count($cells['s2']['applicationIds']) === 1, 'negative control did not reuse one application');

echo "runtime-shift isolation assertions passed\n";
