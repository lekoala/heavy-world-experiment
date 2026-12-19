<?php

declare(strict_types=1);

$file = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/guarantee-propagation.json';
if (!is_file($file)) {
    fwrite(STDERR, "Artifact not found: {$file}\n");
    exit(1);
}
$artifact = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

function gpNeed(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "guarantee-propagation assertion failed: {$message}\n");
        exit(1);
    }
}

/** @return array<array-key,mixed> */
function gpArray(mixed $value, string $label): array
{
    if (!is_array($value)) {
        fwrite(STDERR, "guarantee-propagation assertion failed: {$label} must be an array
");
        exit(1);
    }
    return $value;
}

function gpRow(array $rows, string $case, string $variant): array
{
    foreach ($rows as $row) {
        if (($row['case'] ?? null) === $case && ($row['variant'] ?? null) === $variant) {
            return gpArray($row, $case . '/' . $variant);
        }
    }
    fwrite(STDERR, "guarantee-propagation assertion failed: missing propagation row {$case}/{$variant}
");
    exit(1);
}

function gpEvolutionRow(array $rows, string $change, string $variant): array
{
    foreach ($rows as $row) {
        if (($row['change'] ?? null) === $change && (($row['variant'] ?? null) === $variant)) {
            return gpArray($row, $change . '/' . $variant);
        }
    }
    fwrite(STDERR, "guarantee-propagation assertion failed: missing evolution row {$change}/{$variant}
");
    exit(1);
}

gpNeed(($artifact['schema'] ?? null) === 'heavy-world/guarantee-propagation@1', 'schema mismatch');
$canonical = gpArray($artifact['canonicalEquivalence'] ?? null, 'canonical equivalence');
gpNeed(($canonical['allValidRowsCanonical'] ?? null) === true, 'all valid rows must match the independent canonical result');

$propagation = gpArray($artifact['guaranteePropagation'] ?? null, 'guarantee propagation');
$rows = gpArray($propagation['matrix'] ?? null, 'propagation matrix');
gpNeed(count($rows) === 63, 'expected 63 propagation matrix rows');

foreach (['boundary-manual', 'boundary-assert', 'boundary-local-helpers', 'validated-dto'] as $variant) {
    foreach (['external-negative-quantity', 'external-null-unit-price'] as $case) {
        $row = gpRow($rows, $case, $variant);
        gpNeed(($row['outcome'] ?? null) === 'rejected-contract', "{$variant} must reject {$case}");
    }
}

foreach (['phpdoc-shape', 'documented-suppression'] as $variant) {
    $negative = gpRow($rows, 'external-negative-quantity', $variant);
    gpNeed(($negative['propagatedSilently'] ?? null) === true, "{$variant} must expose silent negative-quantity propagation");
    $numeric = gpRow($rows, 'external-numeric-string-quantity', $variant);
    gpNeed(($numeric['outcome'] ?? null) === 'accepted', "{$variant} must accept numeric-string quantity without runtime enforcement");
    gpNeed(($numeric['canonicalDigestMatch'] ?? null) === true, "{$variant} numeric-string case must show semantic digest equality despite contract breach");
}

foreach (['boundary-manual', 'boundary-assert', 'boundary-local-helpers'] as $variant) {
    $row = gpRow($rows, 'internal-negative-quantity', $variant);
    gpNeed(($row['propagatedSilently'] ?? null) === true, "{$variant} trusted internal reuse must propagate a post-establishment breach silently");
}
$defensiveInternal = gpRow($rows, 'internal-negative-quantity', 'repeated-defensive');
gpNeed(($defensiveInternal['outcome'] ?? null) === 'rejected-contract', 'repeated defensive narrowing must reject the internal output breach');
gpNeed(($defensiveInternal['detectionStage'] ?? null) === 'consumer', 'repeated defensive detection must remain consumer-local');

foreach (['post-boundary-negative-quantity', 'post-boundary-empty-sku'] as $case) {
    $dto = gpRow($rows, $case, 'validated-dto');
    gpNeed(($dto['outcome'] ?? null) === 'rejected-contract', "DTO must reject {$case}");
    gpNeed(($dto['detectionStage'] ?? null) === 'representation', "DTO {$case} must be prevented at representation level");
    $manual = gpRow($rows, $case, 'boundary-manual');
    gpNeed(($manual['propagatedSilently'] ?? null) === true, "mutable-array boundary validation must propagate {$case} silently");
}

$static = gpArray($propagation['staticAnalysis'] ?? null, 'static analysis');
$project = gpArray(gpArray($static['modes'] ?? null, 'static modes')['project-configured'] ?? null, 'project static mode');
gpNeed(($project['totalIssues'] ?? null) === 0, 'production pipeline copies must be clean in project-configured analysis');
$raw = gpArray(gpArray($static['modes'] ?? null, 'static modes')['raw-skip-ignores'] ?? null, 'raw static mode');
$rawFiles = gpArray($raw['files'] ?? null, 'raw static files');
gpNeed(!isset($rawFiles['PhpdocPipeline.php']), 'phpdoc variant must have zero raw diagnostics');
gpNeed(!isset($rawFiles['SuppressedPipeline.php']), 'suppression variant must have zero raw diagnostics');
gpNeed(isset($rawFiles['DefensivePipeline.php']), 'defensive variant must retain raw mixed-input diagnostics');

$evolution = gpArray($artifact['contractEvolution'] ?? null, 'contract evolution');
$evolutionRows = gpArray($evolution['matrix'] ?? null, 'contract evolution matrix');
gpNeed(count($evolutionRows) === 28, 'expected 28 contract evolution rows');
foreach ($evolutionRows as $rowValue) {
    $row = gpArray($rowValue, 'evolution row');
    gpNeed(($row['transformError'] ?? null) === null, 'migration transform must apply');
    $corrected = gpArray($row['correctedMigration'] ?? null, 'corrected migration');
    gpNeed((gpArray($corrected['validEvolvedInput'] ?? null, 'corrected valid')['canonicalDigestMatch'] ?? null) === true, 'corrected migration must preserve valid evolved output');
    gpNeed((gpArray($corrected['invalidEvolvedInput'] ?? null, 'corrected invalid')['outcome'] ?? null) === 'rejected-contract', 'corrected migration must reject the evolved invalid probe');
    $footprint = gpArray($row['footprint'] ?? null, 'migration footprint');
    gpNeed(isset($footprint['validationOrNarrowingLocationsModified'], $footprint['phpdocContractLocationsModified'], $footprint['analyzerExpectationLocationsModified']), 'migration footprint must separate validation, PHPDoc and analyzer-expectation locations');
    $testImpact = gpArray($footprint['testImpact'] ?? null, 'migration test impact');
    gpNeed(($testImpact['behavioralProbesAdded'] ?? null) === 2, 'each corrected migration must add valid and invalid behavioral probes');
    $diagnosticDelta = gpArray($row['diagnostics'] ?? null, 'migration diagnostic delta');
    gpNeed(isset($diagnosticDelta['baselineRawIssues'], $diagnosticDelta['correctedMigrationIssues'], $diagnosticDelta['introduced'], $diagnosticDelta['resolved'], $diagnosticDelta['netIncrease'], $diagnosticDelta['netDecrease'], $diagnosticDelta['introducedIdentities'], $diagnosticDelta['resolvedIdentities']), 'migration diagnostics must separate baseline, corrected, introduced/resolved identities and net counts');
}

$strictManual = gpEvolutionRow($evolutionRows, 'strict-sku-format', 'boundary-manual');
$strictDefensive = gpEvolutionRow($evolutionRows, 'strict-sku-format', 'repeated-defensive');
$strictDto = gpEvolutionRow($evolutionRows, 'strict-sku-format', 'validated-dto');
gpNeed((gpArray($strictManual['footprint'] ?? null, 'strict manual footprint')['sourceLocationsModified'] ?? null) === 1, 'strict sku boundary migration must touch one source location');
gpNeed((gpArray($strictDefensive['footprint'] ?? null, 'strict defensive footprint')['sourceLocationsModified'] ?? null) === 4, 'strict sku defensive migration must touch four consumer locations');
gpNeed((gpArray($strictDto['footprint'] ?? null, 'strict dto footprint')['sourceLocationsModified'] ?? null) === 1, 'strict sku DTO migration must touch one source location');
gpNeed((gpArray($strictManual['footprint'] ?? null, 'strict manual footprint')['validationOrNarrowingLocationsModified'] ?? null) === 1, 'strict sku boundary migration must touch one validation location');
gpNeed((gpArray($strictDefensive['footprint'] ?? null, 'strict defensive footprint')['validationOrNarrowingLocationsModified'] ?? null) === 4, 'strict sku defensive migration must touch four validation locations');

$decimalDefensive = gpEvolutionRow($evolutionRows, 'decimal-unit-price', 'repeated-defensive');
$decimalDto = gpEvolutionRow($evolutionRows, 'decimal-unit-price', 'validated-dto');
gpNeed((gpArray($decimalDefensive['footprint'] ?? null, 'decimal defensive footprint')['validationOrNarrowingLocationsModified'] ?? null) === 5, 'decimal defensive migration must touch five narrowing locations');
gpNeed((gpArray($decimalDto['footprint'] ?? null, 'decimal dto footprint')['validationOrNarrowingLocationsModified'] ?? null) === 1, 'decimal DTO migration must touch one establishment location');
$optionalManual = gpEvolutionRow($evolutionRows, 'optional-unit-price', 'boundary-manual');
gpNeed((gpArray($optionalManual['footprint'] ?? null, 'optional manual footprint')['phpdocContractLocationsModified'] ?? null) === 3, 'optional-price manual migration must expose PHPDoc contract ripple');
$optionalManualDiagnostics = gpArray($optionalManual['diagnostics'] ?? null, 'optional manual diagnostics');
gpNeed(($optionalManualDiagnostics['introduced'] ?? null) === 1 && ($optionalManualDiagnostics['resolved'] ?? null) === 1, 'optional manual migration must show simultaneous introduced and resolved diagnostics hidden by the net count');
gpNeed(($optionalManualDiagnostics['netIncrease'] ?? null) === 0 && ($optionalManualDiagnostics['netDecrease'] ?? null) === 0, 'optional manual net diagnostic count must remain unchanged');

$decimalPhpdoc = gpEvolutionRow($evolutionRows, 'decimal-unit-price', 'phpdoc-shape');
$incompleteDecimal = gpArray(gpArray($decimalPhpdoc['incompleteMigration'] ?? null, 'incomplete decimal')['validEvolvedInput'] ?? null, 'incomplete decimal valid');
gpNeed(($incompleteDecimal['outcome'] ?? null) === 'accepted', 'unmigrated phpdoc must accept decimal input');
gpNeed(($incompleteDecimal['canonicalDigestMatch'] ?? null) === false, 'unmigrated phpdoc decimal input must produce a noncanonical digest');
$strictIncomplete = gpEvolutionRow($evolutionRows, 'strict-sku-format', 'boundary-manual');
gpNeed((gpArray(gpArray($strictIncomplete['incompleteMigration'] ?? null, 'strict incomplete')['invalidEvolvedInput'] ?? null, 'strict incomplete invalid')['outcome'] ?? null) === 'accepted', 'unmigrated boundary implementation must leave the stricter sku defect undetected');

$diagnostics = gpArray($artifact['diagnosticValue'] ?? null, 'diagnostic value');
gpNeed(isset($diagnostics['representativeDiagnostics'], $diagnostics['remediationByGuaranteeAdded'], $diagnostics['analyzerPlacementInvestigation']), 'diagnostic relevance sections missing');

$filesystem = gpArray($artifact['filesystemFollowup'] ?? null, 'filesystem followup');
$append = gpArray($filesystem['appendIntegrity'] ?? null, 'append integrity');
foreach (['unlocked', 'cooperative-lock'] as $mode) {
    $row = gpArray($append[$mode] ?? null, $mode . ' append');
    gpNeed(($row['recordIntegrityHeld'] ?? null) === true, "{$mode} append records must remain parseable in the measured Linux probe");
    gpNeed(($row['missingLogicalRecords'] ?? null) === 0, "{$mode} append probe must not lose logical records");
}
gpNeed(isset($append['interpretationScope']), 'append probe must retain its interpretation scope');

echo "guarantee-propagation artifact contract OK\n";
