<?php

declare(strict_types=1);

$file = $argv[1] ?? null;
if (!is_string($file) || !is_file($file)) {
    fwrite(STDERR, "Usage: php tests/assert-rigor-tax.php <artifact.json>\n");
    exit(1);
}

$data = rigorAsArray(json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), 'artifact');
$adversarialCampaign = (($data['profile']['probe'] ?? false) !== true);
rigorNeed(rigorInt($data['schemaVersion'] ?? null, 'schema version') === 1, 'unsupported schema version');
rigorNeed(rigorString($data['experiment'] ?? null, 'experiment') === 'rigor-tax', 'experiment identity');

$typed = rigorAsArray($data['typed'] ?? null, 'typed evidence');
rigorNeed(rigorString($typed['canonicalEquivalence'] ?? null, 'canonical equivalence') === 'equivalent', 'typed valid outcomes must be canonically equivalent');
rigorNeed(count(rigorAsArray($typed['canonicalValidDigests'] ?? null, 'canonical digests')) === 8, 'eight typed variants expected');

$strict = ['boundary-strict', 'shared-assert', 'local-helpers'];
foreach ($strict as $variant) {
    $cases = rigorCases($typed, $variant);
    foreach ($cases as $case => $row) {
        if ($case === 'valid') {
            rigorNeed(rigorString($row['outcome'] ?? null, 'valid outcome') === 'accepted', "{$variant} valid input must be accepted");
            continue;
        }
        rigorNeed(rigorString($row['outcome'] ?? null, 'outcome') === 'rejected-contract', "{$variant} must reject {$case}");
        rigorNeed(rigorString($row['stage'] ?? null, 'stage') === 'boundary', "{$variant} must reject {$case} at the boundary");
    }
}

$defensive = rigorCases($typed, 'defensive-everywhere');
foreach ($defensive as $case => $row) {
    if ($case === 'valid') {
        continue;
    }
    rigorNeed(rigorString($row['outcome'] ?? null, 'outcome') === 'rejected-contract', "defensive variant must reject {$case}");
    rigorNeed(rigorString($row['stage'] ?? null, 'stage') === 'consumer', "defensive variant must reject {$case} at consumption");
}

foreach (['direct', 'phpdoc-shape', 'shared-types-permissive', 'suppressing-internal'] as $variant) {
    $cases = rigorCases($typed, $variant);
    $propagated = 0;
    foreach ($cases as $case => $row) {
        if ($case === 'valid') {
            continue;
        }
        if (str_starts_with(rigorString($row['outcome'] ?? null, 'outcome'), 'accepted')) {
            $propagated++;
        }
    }
    rigorNeed($propagated >= 6, "{$variant} must visibly propagate at least six injected defects");
}

$typedPerformance = rigorAsArray($typed['performance'] ?? null, 'typed performance');
$defensivePerformance = rigorAsArray($typedPerformance['defensive-everywhere'] ?? null, 'defensive performance');
$boundaryPerformance = rigorAsArray($typedPerformance['boundary-strict'] ?? null, 'boundary performance');
$directPerformance = rigorAsArray($typedPerformance['direct'] ?? null, 'direct performance');
rigorNeed(rigorInt($defensivePerformance['runtimeNarrowingCallsPerBatch'] ?? null, 'defensive narrowing calls') === 3 * rigorInt($boundaryPerformance['runtimeNarrowingCallsPerBatch'] ?? null, 'boundary narrowing calls'), 'defensive validation must perform three times the boundary narrowing calls');
rigorNeed(rigorInt($directPerformance['runtimeNarrowingCallsPerBatch'] ?? null, 'direct narrowing calls') === 0, 'direct variant performs no narrowing calls');

$typedAnalysis = rigorAsArray($typed['staticAnalysis'] ?? null, 'typed analysis');
$modes = rigorAsArray($typedAnalysis['modes'] ?? null, 'analysis modes');
$rawMode = rigorAsArray($modes['raw-skip-ignores'] ?? null, 'raw analysis');
$configuredMode = rigorAsArray($modes['project-configured'] ?? null, 'configured analysis');
$raw = rigorAsArray($rawMode['files'] ?? null, 'raw analysis files');
$configured = rigorAsArray($configuredMode['files'] ?? null, 'configured analysis files');
$directRaw = rigorAsArray($raw['DirectVariant.php'] ?? null, 'direct raw analysis');
$directCodes = rigorAsArray($directRaw['codes'] ?? null, 'direct raw codes');
rigorNeed(rigorInt($directCodes['mixed-operand'] ?? null, 'direct mixed operands') >= 8, 'raw Mago analysis must expose mixed operands in the direct variant');
rigorNeed(!isset($raw['PhpdocShapeVariant.php']), 'raw Mago analysis must be clean for the precise phpdoc shape variant');
$defensiveRaw = rigorAsArray($raw['DefensiveEverywhereVariant.php'] ?? null, 'defensive raw analysis');
$localRaw = rigorAsArray($raw['LocalHelpersVariant.php'] ?? null, 'local raw analysis');
rigorNeed(rigorInt($defensiveRaw['total'] ?? null, 'defensive raw total') > rigorInt($localRaw['total'] ?? null, 'local raw total'), 'defensive narrowing must carry more raw mixed-assignment diagnostics than local helpers');
rigorNeed(isset($configured['DirectVariant.php']), 'project-configured analysis must still retain the direct variant return-type error');
rigorNeed(!isset($raw['SuppressingInternalVariant.php']), 'documented suppression variant must be clean under raw analysis');
rigorNeed(!isset($configured['SuppressingInternalVariant.php']), 'documented suppression variant must be clean under project analysis');

$filesystem = rigorAsArray($data['filesystem'] ?? null, 'filesystem evidence');
$variants = rigorAsArray($filesystem['variants'] ?? null, 'filesystem variants');
$kalyVariant = rigorAsArray($variants['kaly-helpers'] ?? null, 'Kaly filesystem variant');
$kalyOperations = rigorAsArray($kalyVariant['operationsProvided'] ?? null, 'Kaly operations');
rigorNeed(rigorBool($kalyOperations['append'] ?? null, 'Kaly append provided') === false, 'Kaly append helper must remain honestly absent');
$symfonyVariant = rigorAsArray($variants['symfony-filesystem'] ?? null, 'Symfony filesystem variant');
$symfonyGuarantees = rigorAsArray($symfonyVariant['guarantees'] ?? null, 'Symfony guarantees');
rigorNeed(str_contains(rigorString($symfonyGuarantees['shortWriteDetection'] ?? null, 'Symfony short-write detection'), 'yes-api-false'), 'Symfony short-write API detection must be recorded');

$shortWriteProbe = rigorAsArray($filesystem['shortWriteApiProbe'] ?? null, 'short-write API probe');
rigorNeed(rigorBool($shortWriteProbe['returnedFalse'] ?? null, 'short-write probe returned false'), 'file_put_contents short-write probe must return false');
rigorNeed(rigorInt($shortWriteProbe['acceptedBytesBeforeFailure'] ?? null, 'short-write accepted bytes') === 3, 'short-write probe must accept exactly the bounded bytes before failure');

$operationFaults = rigorAsArray($filesystem['operationFaults'] ?? null, 'filesystem operation faults');
rigorNeed(rigorOutcome($operationFaults, 'native-direct', 'read-missing') === 'completed-with-warnings', 'direct missing read must complete only with warnings');
rigorNeed(rigorOutcome($operationFaults, 'native-checked', 'read-missing') === 'rejected-runtime', 'checked missing read must reject');
rigorNeed(rigorOutcome($operationFaults, 'kaly-helpers', 'append-missing-parent') === 'not-provided', 'Kaly append cell must be not provided');
rigorNeed(rigorOutcome($operationFaults, 'symfony-filesystem', 'append-missing-parent') === 'completed', 'Symfony append must create the missing parent in this probe');
if (rigorOutcome($operationFaults, 'native-direct', 'write-in-unwritable-directory') !== 'skipped-root-user') {
    rigorNeed(rigorOutcome($operationFaults, 'native-direct', 'write-in-unwritable-directory') === 'completed-with-warnings', 'direct unwritable write must complete only with warnings');
    rigorNeed(rigorOutcome($operationFaults, 'native-checked', 'write-in-unwritable-directory') === 'rejected-runtime', 'checked unwritable write must reject');
    rigorNeed(rigorOutcome($operationFaults, 'native-checked', 'remove-in-unwritable-directory') === 'rejected-runtime', 'checked unwritable remove must reject');
}

foreach (['native-atomic' => ['old', false], 'symfony-filesystem' => ['new', true], 'kaly-helpers' => ['new', true]] as $variant => $expected) {
    $variantRows = rigorAsArray($operationFaults[$variant] ?? null, $variant . ' operations');
    $symlinkProbe = rigorAsArray($variantRows['write-through-symlink'] ?? null, $variant . ' symlink probe');
    $value = rigorAsArray($symlinkProbe['value'] ?? null, $variant . ' symlink value');
    rigorNeed(rigorString($value['targetContent'] ?? null, 'symlink target content') === $expected[0], $variant . ' symlink target content mismatch');
    rigorNeed(rigorBool($value['linkRemainsSymlink'] ?? null, 'symlink preservation') === $expected[1], $variant . ' symlink preservation mismatch');
}
$checkedOperations = rigorAsArray($operationFaults['native-checked'] ?? null, 'checked operations');
$checkedRemoveTree = rigorAsArray($checkedOperations['remove-tree'] ?? null, 'checked remove-tree');
rigorNeed(rigorString($checkedRemoveTree['value'] ?? null, 'checked remove-tree value') === 'removed', 'checked native removal must remove the tree');

$visibility = rigorAsArray($filesystem['visibilityProbes'] ?? null, 'visibility probes');
foreach (['native-atomic', 'symfony-filesystem', 'contract-minimal-shared-cache'] as $variant) {
    $row = rigorAsArray($visibility[$variant] ?? null, $variant . ' visibility');
    rigorNeed(rigorInt($row['partialLength'] ?? null, 'partial reads') === 0, "{$variant} reader must not observe partial lengths");
    rigorNeed(rigorInt($row['mixedContent'] ?? null, 'mixed reads') === 0, "{$variant} reader must not observe mixed contents");
}
$directVisibility = rigorAsArray($visibility['native-direct'] ?? null, 'direct visibility');
rigorNeed(rigorInt($directVisibility['reads'] ?? null, 'direct reads') > 0, 'direct visibility probe must perform reads');
if ($adversarialCampaign) {
    rigorNeed(rigorInt($directVisibility['partialLength'] ?? null, 'direct partial reads') + rigorInt($directVisibility['mixedContent'] ?? null, 'direct mixed reads') > 0, 'direct visibility campaign must positively demonstrate partial or mixed reads');
}

$interruptions = rigorAsArray($filesystem['interruptionProbes'] ?? null, 'interruption probes');
foreach (['native-atomic', 'symfony-filesystem', 'contract-minimal-shared-cache'] as $variant) {
    $probe = rigorAsArray($interruptions[$variant] ?? null, $variant . ' interruption');
    $samples = rigorAsArray($probe['samples'] ?? null, 'interruption samples');
    rigorNeed(count($samples) >= 1, "{$variant} interruption samples expected");
    foreach ($samples as $sampleValue) {
        $sample = rigorAsArray($sampleValue, 'interruption sample');
        rigorNeed(in_array(rigorString($sample['targetState'] ?? null, 'interrupted target state'), ['old-complete', 'new-complete'], true), "{$variant} interrupted target must remain old-complete or new-complete");
    }
}
$directInterruption = rigorAsArray($interruptions['native-direct'] ?? null, 'direct interruption');
$directInterruptionSamples = rigorAsArray($directInterruption['samples'] ?? null, 'direct interruption samples');
rigorNeed(count($directInterruptionSamples) >= 1, 'direct interruption samples expected');
$directPartialInterruptions = 0;
foreach ($directInterruptionSamples as $sampleValue) {
    $sample = rigorAsArray($sampleValue, 'direct interruption sample');
    if (($sample['targetState'] ?? null) === 'partial-or-mixed') {
        $directPartialInterruptions++;
    }
}
if ($adversarialCampaign) {
    rigorNeed($directPartialInterruptions >= 1, 'direct interruption campaign must positively demonstrate a partial-or-mixed target');
}

$lost = rigorAsArray($filesystem['lostUpdateProbes'] ?? null, 'lost-update probes');
$locked = rigorAsArray($lost['cooperative-flock-around-read-modify-write'] ?? null, 'locked read-modify-write');
rigorNeed(rigorInt($locked['lostUpdates'] ?? null, 'locked lost updates') === 0, 'cooperative lock around the whole read-modify-write must prevent lost updates');
$unlockedAtomicLost = rigorAsArray($lost['unlocked-native-atomic-replacement'] ?? null, 'unlocked atomic replacement lost-update probe');
if ($adversarialCampaign) {
    rigorNeed(rigorInt($unlockedAtomicLost['lostUpdates'] ?? null, 'unlocked atomic lost updates') > 0, 'unlocked atomic replacement campaign must positively demonstrate lost updates without coordination');
}

$mkdirRaces = rigorAsArray($filesystem['mkdirRaceProbes'] ?? null, 'mkdir race probes');
$directMkdirRace = rigorAsArray($mkdirRaces['native-direct'] ?? null, 'direct mkdir race');
$checkedMkdirRace = rigorAsArray($mkdirRaces['native-checked'] ?? null, 'checked mkdir race');
rigorNeed(rigorBool($directMkdirRace['directoryExists'] ?? null, 'direct mkdir race existence'), 'direct mkdir race must leave the directory present');
if ($adversarialCampaign) {
    rigorNeed(rigorInt($directMkdirRace['warningCount'] ?? null, 'direct mkdir race warnings') >= 1, 'direct mkdir race campaign must expose unchecked warnings');
}
rigorNeed(rigorInt($checkedMkdirRace['warningCount'] ?? null, 'checked mkdir race warnings') === 0, 'checked mkdir race must be race-tolerant without warnings');

$runtime = rigorAsArray($filesystem['writeRuntime'] ?? null, 'write runtime');
foreach (['native-direct', 'native-checked', 'native-atomic', 'kaly-helpers', 'symfony-filesystem', 'contract-minimal'] as $variant) {
    rigorNeed(isset($runtime[$variant]), "write runtime row missing for {$variant}");
}

$fsAnalysis = rigorAsArray($filesystem['staticAnalysis'] ?? null, 'filesystem analysis');
$fsModes = rigorAsArray($fsAnalysis['modes'] ?? null, 'filesystem analysis modes');
$fsRaw = rigorAsArray($fsModes['raw-skip-ignores'] ?? null, 'filesystem raw analysis');
rigorNeed(rigorInt($fsRaw['totalIssues'] ?? null, 'filesystem raw issue count') === 0, 'filesystem variant implementations must be clean under raw Mago analysis');
$dependencies = rigorAsArray($data['dependencyRevisions'] ?? null, 'dependency revisions');
rigorNeed(isset($dependencies['lekoala/kaly'], $dependencies['symfony/filesystem'], $dependencies['carthage-software/mago']), 'Kaly, Symfony and Mago dependency revisions must be pinned');

echo "Rigor tax artifact checks passed\n";

function rigorNeed(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Rigor tax assertion failed: {$message}\n");
        exit(1);
    }
}

/** @return array<array-key,mixed> */
function rigorAsArray(mixed $value, string $label): array
{
    if (!is_array($value)) {
        fwrite(STDERR, "Rigor tax assertion failed: {$label} is not an array\n");
        exit(1);
    }

    return $value;
}

function rigorString(mixed $value, string $label): string
{
    if (!is_string($value)) {
        fwrite(STDERR, "Rigor tax assertion failed: {$label} is not a string\n");
        exit(1);
    }

    return $value;
}

function rigorInt(mixed $value, string $label): int
{
    if (!is_int($value)) {
        fwrite(STDERR, "Rigor tax assertion failed: {$label} is not an integer\n");
        exit(1);
    }

    return $value;
}

function rigorBool(mixed $value, string $label): bool
{
    if (!is_bool($value)) {
        fwrite(STDERR, "Rigor tax assertion failed: {$label} is not a boolean\n");
        exit(1);
    }

    return $value;
}

/** @return array<string,array<array-key,mixed>> */
function rigorCases(array $typed, string $variant): array
{
    $variantData = rigorAsArray($typed['variants'][$variant] ?? null, $variant . ' variant');
    $rows = rigorAsArray($variantData['cases'] ?? null, $variant . ' cases');
    $cases = [];
    foreach ($rows as $rowValue) {
        $row = rigorAsArray($rowValue, $variant . ' case');
        $case = rigorString($row['case'] ?? null, 'case name');
        $cases[$case] = $row;
    }

    return $cases;
}

function rigorOutcome(array $operationFaults, string $variant, string $operation): string
{
    $variantRows = rigorAsArray($operationFaults[$variant] ?? null, $variant . ' operations');
    $operationRow = rigorAsArray($variantRows[$operation] ?? null, $operation . ' operation');

    return rigorString($operationRow['outcome'] ?? null, $operation . ' outcome');
}
