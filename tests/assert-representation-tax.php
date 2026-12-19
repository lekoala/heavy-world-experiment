<?php

declare(strict_types=1);

use HeavyWorld\RepresentationTax\CanonicalEvidence;

require dirname(__DIR__) . '/vendor/autoload.php';

$file = $argv[1] ?? null;
if (!is_string($file) || !is_file($file)) {
    fwrite(STDERR, "usage: php tests/assert-representation-tax.php ARTIFACT\n");
    exit(2);
}

$artifact = rtAsArray(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), 'artifact');
rtNeed(rtAsInt($artifact['schemaVersion'] ?? null, 'schemaVersion') === 1, 'unsupported schema version');
rtNeed(rtAsString($artifact['suite'] ?? null, 'suite') === 'representation-tax', 'wrong suite');
$environment = rtAsArray($artifact['environment'] ?? null, 'environment');
rtAsArray($environment['dependencies'] ?? null, 'dependencies');
rtNeed(rtAsString($artifact['executionOrder'] ?? null, 'execution order') === 'forward cell order, reversed on odd-numbered repetitions', 'missing execution-order evidence');
rtNeed(rtAsInt($environment['cpuCores'] ?? null, 'cpuCores') > 0, 'missing CPU evidence');

$fixture = rtAsArray($artifact['fixture'] ?? null, 'fixture');
$profile = rtAsArray($artifact['profile'] ?? null, 'profile');
$orders = rtAsInt($profile['orders'] ?? null, 'orders');
$linesPerOrder = rtAsInt($profile['linesPerOrder'] ?? null, 'linesPerOrder');
$paymentsPerOrder = rtAsInt($profile['paymentAttemptsPerOrder'] ?? null, 'paymentAttemptsPerOrder');
$lines = $orders * $linesPerOrder;
$payments = $orders * $paymentsPerOrder;
rtNeed(rtAsInt($fixture['orders'] ?? null, 'fixture orders') === $orders, 'fixture order count mismatch');
rtNeed(rtAsInt($fixture['orderLines'] ?? null, 'fixture lines') === $lines, 'fixture line count mismatch');
rtNeed(rtAsInt($fixture['paymentAttempts'] ?? null, 'fixture payments') === $payments, 'fixture payment count mismatch');
$orderTotal = rtAsInt($fixture['orderTotalMinor'] ?? null, 'order total');
$lineQuantityTotal = rtAsInt($fixture['lineQuantityTotal'] ?? null, 'line quantity total');
rtNeed($orderTotal === rtAsInt($fixture['confirmedPaymentMinor'] ?? null, 'confirmed payment total'), 'confirmed payment total mismatch');


$negativeCanonical = CanonicalEvidence::aggregate(['negative-control' => ['digest-a', 'digest-b']]);
rtNeed(!$negativeCanonical['equivalent'], 'canonical aggregation negative control did not detect divergent repetitions');
rtNeed($negativeCanonical['uniqueDigestCount'] === 2, 'canonical aggregation negative control drops repeated digests');

$canonical = rtAsArray($artifact['canonical'] ?? null, 'canonical');
rtNeed(count($canonical) === 6, 'missing canonical evidence');
foreach ($canonical as $group => $evidenceValue) {
    $evidence = rtAsArray($evidenceValue, 'canonical evidence');
    rtNeed(rtAsBool($evidence['equivalent'] ?? null, 'canonical equivalence'), $group . ' canonical outputs differ');
    rtNeed(rtAsInt($evidence['uniqueDigestCount'] ?? null, 'unique digests') === 1, $group . ' has multiple canonical digests');
}

$cells = rtAsArray($artifact['cells'] ?? null, 'cells');
rtNeed(count($cells) === 48, 'expected 48 matrix cells');
foreach ($cells as $key => $cellValue) {
    if (!is_string($key)) {
        rtFail('cell key is not a string');
    }
    $cell = rtAsArray($cellValue, 'cell');
    rtNeed(count(rtAsArray($cell['canonicalDigests'] ?? null, 'canonical digests')) === 1, $key . ' repetitions have unstable canonical output');
    $median = rtAsArray($cell['median'] ?? null, 'median');
    foreach (['wallMs', 'driverMs', 'statementCount', 'rowCount', 'columnValueCount', 'bytesProxy', 'readUsedDeltaBytes', 'peakReadDeltaBytes'] as $field) {
        rtAsFloat($median[$field] ?? null, $field);
    }
    rtNeed(rtAsFloat($median['wallMs'] ?? null, 'wallMs') > 0, $key . ' has no wall time');
    rtNeed(rtAsInt($median['statementCount'] ?? null, 'statementCount') >= 1, $key . ' has no SQL statement');

    $samples = rtAsArray($cell['samples'] ?? null, 'samples');
    foreach ($samples as $sampleValue) {
        $sample = rtAsArray($sampleValue, 'sample');
        $facts = rtAsArray($sample['canonicalFacts'] ?? null, 'canonical facts');
        rtNeed(rtAsInt($facts['orderCount'] ?? null, 'canonical order count') === $orders, $key . ' canonical order count mismatch');
        $expectsLines = str_starts_with($key, 'collection/') || str_starts_with($key, 'multi-collection/');
        $expectsPayments = str_starts_with($key, 'multi-collection/');
        rtNeed(rtAsInt($facts['lineCountTotal'] ?? null, 'canonical line count') === ($expectsLines ? $lines : 0), $key . ' canonical line count mismatch');
        rtNeed(rtAsInt($facts['quantityTotal'] ?? null, 'canonical quantity total') === ($expectsLines ? $lineQuantityTotal : 0), $key . ' canonical quantity mismatch');
        rtNeed(rtAsInt($facts['paymentAttemptCountTotal'] ?? null, 'canonical payment count') === ($expectsPayments ? $payments : 0), $key . ' canonical payment count mismatch');
        rtNeed(rtAsInt($facts['confirmedPaymentMinor'] ?? null, 'canonical confirmed total') === ($expectsPayments ? $orderTotal : 0), $key . ' canonical confirmed total mismatch');
        $detailed = str_contains($key, '/detailed/');
        rtNeed(rtAsInt($facts['detailLineCount'] ?? null, 'canonical detail lines') === ($detailed && $expectsLines ? $lines : 0), $key . ' canonical detail line cardinality mismatch');
        rtNeed(rtAsInt($facts['detailPaymentCount'] ?? null, 'canonical detail payments') === ($detailed && $expectsPayments ? $payments : 0), $key . ' canonical detail payment cardinality mismatch');
    }
}

$cell = static function (string $shape, string $view, string $variant) use ($cells): array {
    $key = $shape . '/' . $view . '/' . $variant;
    rtNeed(isset($cells[$key]), 'missing cell ' . $key);
    return rtAsArray($cells[$key], 'cell ' . $key);
};
$median = static fn (array $cell): array => rtAsArray($cell['median'] ?? null, 'median');

foreach (['detailed', 'summary'] as $view) {
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r1-doctrine-lazy'))['statementCount'] ?? null, 'R1 statements') === 1 + (2 * $orders), 'R1 multi statement count mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r1-doctrine-lazy'))['rowCount'] ?? null, 'R1 rows') === $orders + $lines + $payments, 'R1 multi row count mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r2-doctrine-fetch-join'))['statementCount'] ?? null, 'R2 statements') === 1, 'R2 multi statement count mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r2-doctrine-fetch-join'))['rowCount'] ?? null, 'R2 rows') === $orders * $linesPerOrder * $paymentsPerOrder, 'R2 multi multiplication mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r3-doctrine-grouped'))['statementCount'] ?? null, 'R3 statements') === 3, 'R3 multi statement count mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r3-doctrine-grouped'))['rowCount'] ?? null, 'R3 rows') === $orders + $lines + $payments, 'R3 multi row count mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r5-sql-join'))['rowCount'] ?? null, 'R5 rows') === $orders * $linesPerOrder * $paymentsPerOrder, 'R5 multi multiplication mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r6-sql-grouped'))['rowCount'] ?? null, 'R6 rows') === $orders + $lines + $payments, 'R6 multi row count mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r7-postgres-json'))['rowCount'] ?? null, 'R7 rows') === $orders, 'R7 multi row count mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', $view, 'r8-sql-minimal'))['rowCount'] ?? null, 'R8 rows') >= $orders, 'R8 multi row count mismatch');

    rtNeed(rtAsInt($median($cell('collection', $view, 'r1-doctrine-lazy'))['statementCount'] ?? null, 'R1 collection statements') === 1 + $orders, 'R1 collection statement count mismatch');
    rtNeed(rtAsInt($median($cell('collection', $view, 'r2-doctrine-fetch-join'))['rowCount'] ?? null, 'R2 collection rows') === $lines, 'R2 collection row count mismatch');
    rtNeed(rtAsInt($median($cell('collection', $view, 'r6-sql-grouped'))['rowCount'] ?? null, 'R6 collection rows') === $orders + $lines, 'R6 collection row count mismatch');
    rtNeed(rtAsInt($median($cell('collection', $view, 'r7-postgres-json'))['rowCount'] ?? null, 'R7 collection rows') === $orders, 'R7 collection row count mismatch');
}

$retentionProbe = rtAsArray($artifact['retentionProbe'] ?? null, 'retention probe');
rtNeed(count($retentionProbe) === 12, 'expected 12 retention probe cells');
foreach ($retentionProbe as $key => $probeValue) {
    $probe = rtAsArray($probeValue, 'retention probe cell');
    $series = rtAsArray($probe['series'] ?? null, 'retention series');
    rtNeed(count($series) === 5, $key . ' does not contain five successive reads');
    $digests = [];
    foreach ($series as $readValue) {
        $read = rtAsArray($readValue, 'retention read');
        $digests[rtAsString($read['canonicalDigest'] ?? null, 'retention digest')] = true;
    }
    rtNeed(count($digests) === 1, $key . ' canonical output changed across successive reads');
}
foreach (['r1-doctrine-lazy', 'r2-doctrine-fetch-join', 'r3-doctrine-grouped'] as $variant) {
    $retainedProbe = rtAsArray($retentionProbe[$variant . '/retained'] ?? null, 'retained probe');
    $resetProbe = rtAsArray($retentionProbe[$variant . '/reset'] ?? null, 'reset probe');
    $retainedSeries = rtAsArray($retainedProbe['series'] ?? null, 'retained series');
    $resetSeries = rtAsArray($resetProbe['series'] ?? null, 'reset series');
    $retainedFinal = rtAsArray(end($retainedSeries), 'retained final read');
    $resetFinal = rtAsArray(end($resetSeries), 'reset final read');
    $retainedAfter = rtAsArray($retainedFinal['afterReset'] ?? null, 'retained memory');
    $resetAfter = rtAsArray($resetFinal['afterReset'] ?? null, 'reset memory');
    rtNeed(rtAsInt($retainedAfter['usedBytes'] ?? null, 'retained used bytes') > rtAsInt($resetAfter['usedBytes'] ?? null, 'reset used bytes'), $variant . ' reset does not release retained entities');
}

foreach (['r1-doctrine-lazy', 'r2-doctrine-fetch-join', 'r3-doctrine-grouped'] as $variant) {
    rtNeed(rtAsInt($median($cell('multi-collection', 'detailed', $variant))['identityMapEntries'] ?? null, 'identity map') === $orders + $lines + $payments, $variant . ' identity map size mismatch');
    rtNeed(rtAsInt($median($cell('multi-collection', 'detailed', $variant))['materializedObjectCount'] ?? null, 'entity object count') === $orders + $lines + $payments, $variant . ' entity object count mismatch');
    rtNeed(rtAsFloat($median($cell('multi-collection', 'detailed', $variant))['retainedAfterReleaseUsedBytes'] ?? null, 'retained after release') > rtAsFloat($median($cell('multi-collection', 'detailed', $variant))['retainedAfterResetUsedBytes'] ?? null, 'retained after reset'), $variant . ' does not demonstrate identity-map retention');
}
rtNeed(rtAsInt($median($cell('multi-collection', 'detailed', 'r4-doctrine-projection'))['identityMapEntries'] ?? null, 'R4 identity map') === 0, 'R4 unexpectedly retains entities');
rtNeed(rtAsInt($median($cell('multi-collection', 'detailed', 'r4-doctrine-projection'))['materializedObjectCount'] ?? null, 'R4 DTO count') === $orders * $linesPerOrder * $paymentsPerOrder, 'R4 detailed DTO count mismatch');
rtNeed(rtAsInt($median($cell('multi-collection', 'detailed', 'r7-postgres-json'))['jsonDocumentCount'] ?? null, 'R7 JSON count') === 2 * $orders, 'R7 JSON document count mismatch');
rtNeed(rtAsInt($median($cell('multi-collection', 'detailed', 'r5-sql-join'))['identityMapEntries'] ?? null, 'direct identity map') === 0, 'direct SQL unexpectedly retains entities');

echo "representation-tax artifact structural checks passed\n";

function rtNeed(bool $condition, string $message): void
{
    if (!$condition) {
        rtFail($message);
    }
}

/** @return array<array-key,mixed> */
function rtAsArray(mixed $value, string $label): array
{
    if (!is_array($value)) {
        rtFail($label . ' is not an array');
    }
    return $value;
}

function rtAsInt(mixed $value, string $label): int
{
    if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
        rtFail($label . ' is not an integer');
    }
    return (int) $value;
}

function rtAsFloat(mixed $value, string $label): float
{
    if (!is_int($value) && !is_float($value) && !is_numeric($value)) {
        rtFail($label . ' is not numeric');
    }
    return (float) $value;
}

function rtAsString(mixed $value, string $label): string
{
    if (!is_string($value)) {
        rtFail($label . ' is not a string');
    }
    return $value;
}

function rtAsBool(mixed $value, string $label): bool
{
    if (!is_bool($value)) {
        rtFail($label . ' is not a boolean');
    }
    return $value;
}

function rtFail(string $message): never
{
    fwrite(STDERR, "representation-tax assertion failed: {$message}\n");
    exit(1);
}
