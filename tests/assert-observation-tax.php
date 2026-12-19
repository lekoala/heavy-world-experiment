<?php

declare(strict_types=1);

$path = $argv[1] ?? 'benchmarks/results/observation-tax.json';
$data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($data)) {
    throw new RuntimeException('Invalid observation artifact');
}

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};
$floatValue = static function (mixed $value): float {
    if (is_int($value) || is_float($value)) {
        return (float) $value;
    }
    return 0.0;
};

$check(($data['suite'] ?? null) === 'observation-tax-feasibility', 'suite identity mismatch');
$check(isset($data['reference']['canonicalDigest'], $data['reference']['loopChecksum']), 'missing independent canonical references');
$check(is_array($data['samples'] ?? null) && $data['samples'] !== [], 'missing samples');
$check(is_array($data['cells'] ?? null) && count($data['cells']) === 30, 'expected 30 probe cells');
$check(is_array($data['utility']['sql'] ?? null) && is_array($data['utility']['loop'] ?? null), 'missing utility matrix');
$check(is_array($data['distortion'] ?? null) && $data['distortion'] !== [], 'missing distortion matrix');

$samples = $data['samples'] ?? [];
foreach (is_array($samples) ? $samples : [] as $sampleData) {
    $sample = is_array($sampleData) ? $sampleData : [];
    $label = ($sample['kind'] ?? '?') . '/' . ($sample['workload'] ?? '?') . '/' . ($sample['observerLabel'] ?? '?') . '#' . ($sample['repetition'] ?? '?');
    $check(($sample['canonicalMatch'] ?? false) === true, $label . ' canonical mismatch');
    $check(isset($sample['setupMs'], $sample['processSelfMs'], $sample['parentWallMs']), $label . ' missing startup or process cost evidence');
    $observer = $sample['observer'] ?? '';
    $operationMs = $sample['observation']['operationMs'] ?? [];
    if (($sample['kind'] ?? null) === 'loop' && in_array($observer, ['o3', 'o4'], true) && is_array($operationMs)) {
        $normalizeMs = $floatValue($operationMs['normalize'] ?? 0.0);
        $itemMs = $floatValue($operationMs['item'] ?? 0.0);
        $check($normalizeMs <= $itemMs + 0.002, $label . ' nested normalize durations exceed their inclusive item duration');
        $check($itemMs <= $floatValue($sample['workloadWallMs'] ?? 0.0) + 0.002, $label . ' inclusive item duration exceeds workload wall time');
    }
    $fidelity = $sample['fidelity'] ?? [];
    $fidelity = is_array($fidelity) ? $fidelity : [];
    $structural = array_key_exists('structuralMatch', $fidelity) ? $fidelity['structuralMatch'] : 'missing';
    if (in_array($observer, ['o0', 'o1'], true)) {
        $check($structural === null, $label . ' should not report in-path structural fidelity outside its contract');
    } else {
        $check($structural === true, $label . ' structural observation does not match independent reference facts');
    }
}

$sqlFacts = $data['reference']['sqlFacts'] ?? [];
$check(($sqlFacts['repeated-queries']['statementCount'] ?? 0) > ($sqlFacts['grouped-reference']['statementCount'] ?? 0), 'repeated-query reference fact does not amplify statements');
$check(($sqlFacts['repeated-queries']['rowCount'] ?? 0) === ($sqlFacts['grouped-reference']['rowCount'] ?? -1), 'repeated-query reference rows should remain canonical rows');
$check(($sqlFacts['join-multiplied']['rowCount'] ?? 0) > ($sqlFacts['grouped-reference']['rowCount'] ?? 0), 'join reference fact does not amplify transferred rows');

foreach (['o2', 'o3', 'o4-collect', 'o4-export'] as $observer) {
    $utility = $data['utility']['sql'][$observer] ?? [];
    $check(($utility['repeatedQueries']['detection'] ?? null) === 'detected', $observer . ' does not structurally detect repeated queries');
    $check(($utility['joinMultiplication']['detection'] ?? null) === 'detected', $observer . ' does not structurally detect join multiplication');
}
foreach (['o0', 'o1'] as $observer) {
    $utility = $data['utility']['sql'][$observer] ?? [];
    $check(($utility['repeatedQueries']['detection'] ?? null) === 'inferential-coarse-only', $observer . ' SQL detection contract is incorrect');
    $check(($utility['repeatedQueries']['localization'] ?? null) === 'not-in-contract', $observer . ' SQL localization should be outside the contract');
}
foreach (['o3', 'o4-collect', 'o4-export'] as $observer) {
    $check(($data['utility']['sql'][$observer]['repeatedQueries']['localization'] ?? null) === 'query-fingerprint', $observer . ' SQL repeated-query localization missing');
    $check(($data['utility']['loop'][$observer]['redundantNormalization']['detection'] ?? null) === 'detected', $observer . ' loop redundant-call detection missing');
}
foreach (['o0', 'o1', 'o2'] as $observer) {
    $check(($data['utility']['loop'][$observer]['redundantNormalization']['localization'] ?? null) === 'not-in-contract', $observer . ' loop localization should be outside the declared contract');
}
foreach (['o4-collect', 'o4-export'] as $observer) {
    $check(($data['utility']['sql'][$observer]['repeatedQueries']['explanation'] ?? null) === 'retained-event-sequence', $observer . ' SQL retained-event explanation missing');
    $check(($data['utility']['loop'][$observer]['redundantNormalization']['explanation'] ?? null) === 'retained-event-sequence', $observer . ' loop retained-event explanation missing');
}

$collectKey = 'sql/grouped-reference/o4-collect';
$exportKey = 'sql/grouped-reference/o4-export';
$check(isset($data['cells'][$collectKey], $data['cells'][$exportKey]), 'missing SQL collection/export cells');
$check((int) ($data['cells'][$collectKey]['median']['eventExportBytes'] ?? -1) === 0, 'o4-collect unexpectedly exports events');
$check((int) ($data['cells'][$exportKey]['median']['eventExportBytes'] ?? 0) > 0, 'o4-export has no serialized event artifact');
$check((int) ($data['cells'][$exportKey]['median']['observation']['retainedEventCount'] ?? 0) > 0, 'o4-export retains no events');

$rankings = $data['rankings'] ?? [];
foreach (is_array($rankings) ? $rankings : [] as $kind => $byObserver) {
    $check(isset($byObserver['o0'], $byObserver['o4-export']), $kind . ' ranking preservation comparison incomplete');
}

if ($failures !== []) {
    fwrite(STDERR, "observation-tax assertions failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo 'observation-tax artifact assertions passed' . "\n";
