<?php

declare(strict_types=1);

/** Structural assertions for the committed P4a synchronization-matrix artifact. */

$matrixPath = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/concurrent-development-matrix.json';
$expectedRepetitions = 3;
foreach (array_slice($argv, 2) as $argument) {
    if (str_starts_with($argument, '--expected-repetitions=')) {
        $expectedRepetitions = (int) substr($argument, strlen('--expected-repetitions='));
    }
}
$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};
$matrix = json_decode((string) file_get_contents($matrixPath), true);
$check(is_array($matrix), 'matrix artifact is not valid JSON');
if (!is_array($matrix)) {
    fwrite(STDERR, "FAIL concurrent-development matrix artifact\n");
    exit(1);
}
/** @var array<string,mixed> $matrix */

$number = static function (mixed $value): float {
    return is_int($value) || is_float($value) ? (float) $value : -1.0;
};
$metric = static function (array $workflow, string $key) use ($number): float {
    return $number($workflow['median'][$key] ?? null);
};
$summaryMetric = static function (array $summary, string $key) use ($number): float {
    return $number($summary[$key] ?? null);
};
$category = static function (array $workflow, string $key): array {
    return is_array($workflow['median']['validationWorkByCategory'][$key] ?? null)
        ? $workflow['median']['validationWorkByCategory'][$key]
        : ['executions' => 0, 'tests' => 0];
};
$upstreamClass = static function (array $workflow, string $key): array {
    return is_array($workflow['median']['validationWorkByUpstreamClass'][$key] ?? null)
        ? $workflow['median']['validationWorkByUpstreamClass'][$key]
        : ['executions' => 0, 'tests' => 0];
};
$checkMetric = static function (array $workflow, string $workflowName, string $key, float $expected) use (&$failures, $metric): void {
    if ($metric($workflow, $key) !== $expected) {
        $failures[] = $workflowName . ' ' . $key . ': expected ' . $expected . ', got ' . $metric($workflow, $key);
    }
};
$checkCategory = static function (array $workflow, string $workflowName, string $key, int $executions, int $tests) use (&$failures, $category): void {
    $actual = $category($workflow, $key);
    $actualExecutions = is_int($actual['executions'] ?? null) || is_float($actual['executions'] ?? null) ? (float) $actual['executions'] : -1.0;
    $actualTests = is_int($actual['tests'] ?? null) || is_float($actual['tests'] ?? null) ? (float) $actual['tests'] : -1.0;
    if ($actualExecutions !== (float) $executions || $actualTests !== (float) $tests) {
        $failures[] = $workflowName . ' category ' . $key . ': expected ' . $executions . '/' . $tests . ', got ' . $actualExecutions . '/' . $actualTests;
    }
};
$checkUpstreamClass = static function (array $workflow, string $workflowName, string $key, int $executions, int $tests) use (&$failures, $upstreamClass): void {
    $actual = $upstreamClass($workflow, $key);
    $actualExecutions = is_int($actual['executions'] ?? null) || is_float($actual['executions'] ?? null) ? (float) $actual['executions'] : -1.0;
    $actualTests = is_int($actual['tests'] ?? null) || is_float($actual['tests'] ?? null) ? (float) $actual['tests'] : -1.0;
    if ($actualExecutions !== (float) $executions || $actualTests !== (float) $tests) {
        $failures[] = $workflowName . ' upstream class ' . $key . ': expected ' . $executions . '/' . $tests . ', got ' . $actualExecutions . '/' . $actualTests;
    }
};

$check(($matrix['matrix'] ?? false) === true, 'artifact is not labelled as a matrix');
$check(str_ends_with((string) ($matrix['protocolVersion'] ?? ''), '-matrix-2'), 'matrix protocol revision is not matrix-2');
$check(($matrix['probe'] ?? true) === false, 'matrix artifact is incorrectly labelled as a probe');
$check(($matrix['successful'] ?? false) === true, 'matrix did not pass');
$check(($matrix['failures'] ?? ['missing']) === [], 'matrix artifact contains failures');
$check((int) ($matrix['medianRepetitions'] ?? 0) === $expectedRepetitions, 'matrix repetition count differs');
$check(is_string($matrix['meta']['php'] ?? null), 'matrix artifact lacks pinned PHP metadata');
$check(is_string($matrix['meta']['postgresql'] ?? null), 'matrix artifact lacks pinned PostgreSQL metadata');
$check(is_string($matrix['meta']['dependencies']['lekoala/kaly-tests'] ?? null), 'matrix artifact lacks pinned kaly-tests metadata');
$check(($matrix['meta']['workerCount'] ?? null) === 1, 'matrix artifact lacks pinned worker count');
$check(($matrix['meta']['profile'] ?? null) === 'small', 'matrix artifact lacks pinned profile');
$check(($matrix['meta']['testSuite'] ?? null) === 'tests/Integration', 'matrix artifact lacks pinned test suite identity');
$check(is_string($matrix['meta']['corpusSha256'] ?? null), 'matrix artifact lacks corpus hash metadata');

$expected = [
    // workflow => [development syncs, integration syncs, selections, validations, tests, constructions, reuses, restorations]
    'A' => [27, 4, 37, 37, 1323, 24, 10, 34],
    'B' => [0, 4, 9, 14, 596, 9, 5, 14],
    'C' => [6, 4, 15, 20, 760, 12, 5, 17],
    'D' => [19, 4, 29, 32, 1225, 20, 9, 29],
    'Dx' => [17, 4, 27, 30, 1192, 19, 8, 27],
];
foreach ($expected as $workflowName => $values) {
    $workflow = $matrix['workflows'][$workflowName] ?? null;
    $check(is_array($workflow), $workflowName . ' workflow is missing');
    if (!is_array($workflow)) {
        continue;
    }
    [$syncs, $integrationSyncs, $selections, $validations, $tests, $constructions, $reuses, $restorations] = $values;
    $checkMetric($workflow, $workflowName, 'synchronizations', (float) $syncs);
    $checkMetric($workflow, $workflowName, 'integrationSynchronizations', (float) $integrationSyncs);
    $checkMetric($workflow, $workflowName, 'selectionComputations', (float) $selections);
    $checkMetric($workflow, $workflowName, 'validationExecutions', (float) $validations);
    $checkMetric($workflow, $workflowName, 'executedTests', (float) $tests);
    $checkMetric($workflow, $workflowName, 'artifactConstructions', (float) $constructions);
    $checkMetric($workflow, $workflowName, 'artifactReuses', (float) $reuses);
    $checkMetric($workflow, $workflowName, 'verifiedFreshArtifactReuses', (float) $reuses);
    $checkMetric($workflow, $workflowName, 'verifiedStaleArtifactReuses', 0.0);
    $checkMetric($workflow, $workflowName, 'candidateVerdictInvalidations', 1.0);
    $checkMetric($workflow, $workflowName, 'invalidatedFinalValidationExecutions', 1.0);
    $checkMetric($workflow, $workflowName, 'artifactRestorations', (float) $restorations);
    $checkMetric($workflow, $workflowName, 'worldArtifactValidations', (float) $restorations);
    $checkMetric($workflow, $workflowName, 'noWorldArtifactValidations', (float) ($validations - $restorations));
    $checkMetric($workflow, $workflowName, 'semanticAdaptations', 1.0);
    $check($number($workflow['median']['finalIntegration']['tasksAccepted'] ?? null) === 3.0, $workflowName . ' does not accept all three tasks');
    $check((int) ($workflow['repetitions'] ?? 0) === ($workflowName === 'Dx' ? 1 : $expectedRepetitions), $workflowName . ' repetition count differs');
}

$expectedExecutionShape = [
    // workflow => [selective invocations, full invocations, subset scope, full-suite scope, empty-plan reuse, textual conflicts, resolution applications, failed candidates]
    'A' => [33, 4, 20, 17, 4, 1, 1, 0],
    'B' => [9, 5, 5, 9, 0, 2, 2, 1],
    'C' => [15, 5, 8, 12, 0, 1, 1, 1],
    'D' => [28, 4, 15, 17, 1, 1, 1, 0],
    'Dx' => [26, 4, 12, 18, 1, 1, 1, 0],
];
foreach ($expectedExecutionShape as $workflowName => $values) {
    $workflow = $matrix['workflows'][$workflowName] ?? [];
    if (!is_array($workflow)) {
        continue;
    }
    [$selective, $full, $subset, $fullSuite, $emptyReuse, $conflicts, $resolutions, $failedCandidates] = $values;
    $checkMetric($workflow, $workflowName, 'selectiveRunnerInvocations', (float) $selective);
    $checkMetric($workflow, $workflowName, 'fullRunnerInvocations', (float) $full);
    $checkMetric($workflow, $workflowName, 'subsetValidationExecutions', (float) $subset);
    $checkMetric($workflow, $workflowName, 'fullSuiteValidationExecutions', (float) $fullSuite);
    $checkMetric($workflow, $workflowName, 'emptyPlanReuseDecisions', (float) $emptyReuse);
    $checkMetric($workflow, $workflowName, 'textualConflicts', (float) $conflicts);
    $checkMetric($workflow, $workflowName, 'conflictResolutionApplications', (float) $resolutions);
    $checkMetric($workflow, $workflowName, 'failedIntegrationCandidates', (float) $failedCandidates);
}

foreach (['A', 'B', 'C', 'D', 'Dx'] as $workflowName) {
    $workflow = $matrix['workflows'][$workflowName] ?? [];
    if (!is_array($workflow)) {
        continue;
    }
    $summaries = is_array($workflow['repetitionSummaries'] ?? null) ? $workflow['repetitionSummaries'] : [];
    $expectedSummaryCount = $workflowName === 'Dx' ? 1 : $expectedRepetitions;
    $check(count($summaries) === $expectedSummaryCount, $workflowName . ' repetition summary count differs');
    foreach ($summaries as $summary) {
        if (!is_array($summary)) {
            $failures[] = $workflowName . ' has a malformed repetition summary';
            continue;
        }
        $label = $workflowName . ' repetition ' . (string) ($summary['repetition'] ?? '?');
        $check($summaryMetric($summary, 'verifiedStaleArtifactReuses') === 0.0, $label . ' has a verified stale artifact reuse');
        $check(
            $summaryMetric($summary, 'verifiedFreshArtifactReuses') === $summaryMetric($summary, 'artifactReuses'),
            $label . ' does not independently verify every artifact reuse as fresh',
        );
        $check($number($summary['finalIntegration']['tasksAccepted'] ?? null) === 3.0, $label . ' does not integrate all three tasks');
        $check($summaryMetric($summary, 'candidateVerdictInvalidations') === 1.0, $label . ' lacks the U09 verdict invalidation');
        $check($summaryMetric($summary, 'invalidatedFinalValidationExecutions') === 1.0, $label . ' lacks the invalidated final validation after U09');
        $treeHash = $summary['finalIntegration']['treeHash'] ?? null;
        $check(is_string($treeHash) && preg_match('/^[0-9a-f]{40}$/', $treeHash) === 1, $label . ' lacks a final integration tree hash');
    }
}

for ($repetition = 1; $repetition <= $expectedRepetitions; $repetition++) {
    $treeHashes = [];
    foreach (['A', 'B', 'C', 'D'] as $workflowName) {
        $workflow = $matrix['workflows'][$workflowName] ?? [];
        if (!is_array($workflow)) {
            continue;
        }
        foreach ((is_array($workflow['repetitionSummaries'] ?? null) ? $workflow['repetitionSummaries'] : []) as $summary) {
            if (!is_array($summary) || (int) ($summary['repetition'] ?? 0) !== $repetition) {
                continue;
            }
            $treeHash = $summary['finalIntegration']['treeHash'] ?? null;
            if (is_string($treeHash)) {
                $treeHashes[$workflowName] = $treeHash;
            }
        }
    }
    $check(count($treeHashes) === 4, 'final tree comparison lacks a valid workflow tree hash for repetition ' . $repetition);
    $check(count(array_unique(array_values($treeHashes))) === 1, 'final integration Git trees differ across valid workflows for repetition ' . $repetition);
}
$finalTreeEquality = $matrix['finalTreeEquality'] ?? [];
$check(($finalTreeEquality['complete'] ?? false) === true, 'matrix final tree comparison is incomplete');
$check(($finalTreeEquality['allEqual'] ?? false) === true, 'matrix final tree comparison does not report equality');

$workflowA = $matrix['workflows']['A'] ?? [];
$workflowB = $matrix['workflows']['B'] ?? [];
$workflowC = $matrix['workflows']['C'] ?? [];
$workflowD = $matrix['workflows']['D'] ?? [];
$checkCategory($workflowA, 'A', 'sync-impact-unrelated', 10, 153);
$checkCategory($workflowA, 'A', 'sync-impact-relevant', 13, 597);
$checkCategory($workflowB, 'B', 'necessary-task-checkpoint', 9, 322);
$checkCategory($workflowB, 'B', 'final-integration', 5, 274);
$checkCategory($workflowC, 'C', 'sync-impact-unrelated', 3, 3);
$checkCategory($workflowC, 'C', 'sync-impact-relevant', 3, 158);
$checkCategory($workflowD, 'D', 'sync-impact-unrelated', 5, 55);
$checkCategory($workflowD, 'D', 'sync-impact-relevant', 13, 597);
$checkCategory($workflowD, 'D', 'necessary-adaptation-validation', 1, 29);

foreach ([
    ['A', 'unrelated-presentation', 3, 3],
    ['A', 'independent-domain-change', 3, 42],
    ['A', 'artifact-data-input', 3, 158],
    ['A', 'textual-conflict', 2, 52],
    ['A', 'semantic-conflict-no-textual-overlap', 4, 114],
    ['A', 'shared-infrastructure', 3, 161],
    ['A', 'artifact-schema-shape', 3, 164],
    ['A', 'post-validation-candidate-invalidation', 3, 85],
    ['C', 'unrelated-documentation', 3, 3],
    ['C', 'unrelated-presentation', 3, 3],
    ['C', 'independent-domain-change', 3, 158],
    ['C', 'artifact-data-input', 3, 158],
    ['C', 'textual-conflict', 3, 158],
    ['D', 'unrelated-documentation', 3, 3],
    ['D', 'unrelated-presentation', 3, 3],
    ['D', 'independent-domain-change', 3, 158],
    ['D', 'artifact-data-input', 3, 158],
    ['D', 'textual-conflict', 2, 52],
    ['D', 'semantic-conflict-no-textual-overlap', 4, 140],
    ['D', 'shared-infrastructure', 3, 161],
    ['D', 'artifact-schema-shape', 3, 164],
    ['D', 'post-validation-candidate-invalidation', 2, 57],
] as [$workflowName, $class, $executions, $tests]) {
    $workflow = $matrix['workflows'][$workflowName] ?? [];
    if (is_array($workflow)) {
        $checkUpstreamClass($workflow, $workflowName, $class, $executions, $tests);
    }
}

$control = $matrix['negativeControls']['unconditionalArtifactReuse'] ?? [];
$check(($control['allStale'] ?? false) === true, 'unconditional artifact reuse is not stale after U04/U08/U09');
$check(($control['allSmokePassed'] ?? false) === true, 'unconditional artifact smoke scenario does not pass while stale');
foreach (['U04', 'U08', 'U09'] as $eventId) {
    $result = $control['events'][$eventId] ?? [];
    $check(($result['staleAgainstIndependentCanonicalTruth'] ?? false) === true, $eventId . ' unconditional reuse is not independently stale');
    $check(($result['smokeExitCode'] ?? 1) === 0 && ($result['smokeTests'] ?? 0) === 1 && ($result['smokePassed'] ?? 0) === 1, $eventId . ' smoke control is not a passing single test');
}

$dImmediate = false;
$dxDelayed = false;
$acceptanceHeadMismatch = false;
$artifactDemandMismatch = false;
$missingMeasuredCpu = false;
$nonPositiveMeasuredCpu = false;
$missingConstructionBoundary = false;
$missingCanonicalTruthDigest = false;
$unverifiedOrStaleArtifactReuse = false;
$missingRepetition = false;
$failedValidationWithoutCpu = false;
$passingSharedBaselines = 0;
$lastSuccessfulFinalValidation = [];
$matrixEvents = is_array($matrix['events'] ?? null) ? $matrix['events'] : [];
foreach ($matrixEvents as $event) {
    if (!is_array($event)) {
        continue;
    }
    $eventKey = implode('|', [(string) ($event['workflow'] ?? ''), (string) ($event['repetition'] ?? ''), (string) ($event['taskId'] ?? '')]);
    if (in_array($event['workflow'] ?? null, ['A', 'B', 'C', 'D', 'Dx'], true) && !is_int($event['repetition'] ?? null)) {
        $missingRepetition = true;
    }
    if (in_array($event['type'] ?? null, ['validation-plan', 'validation'], true)) {
        if (!is_numeric($event['cpuMs'] ?? null)) {
            $missingMeasuredCpu = true;
        } elseif ((float) $event['cpuMs'] <= 0.0) {
            $nonPositiveMeasuredCpu = true;
        }
    }
    $rawCpuMs = $event['cpuMs'] ?? null;
    $eventCpuMs = is_int($rawCpuMs) || is_float($rawCpuMs) ? (float) $rawCpuMs : 0.0;
    if (($event['type'] ?? null) === 'validation' && (int) ($event['exitCode'] ?? 1) !== 0 && $eventCpuMs <= 0.0) {
        $failedValidationWithoutCpu = true;
    }
    if (($event['type'] ?? null) === 'validation' && ($event['evidenceCategory'] ?? null) === 'shared-baseline' && (int) ($event['exitCode'] ?? 1) === 0) {
        $passingSharedBaselines++;
    }
    if (($event['type'] ?? null) === 'artifact-construction' && (!is_numeric($event['wallMs'] ?? null) || !is_numeric($event['processWallMs'] ?? null))) {
        $missingConstructionBoundary = true;
    }
    if (($event['type'] ?? null) === 'artifact-reuse' && in_array($event['workflow'] ?? null, ['A', 'B', 'C', 'D', 'Dx'], true) && (($event['freshnessVerified'] ?? false) !== true || ($event['fresh'] ?? false) !== true)) {
        $unverifiedOrStaleArtifactReuse = true;
    }
    if (($event['type'] ?? null) === 'artifact-reuse' && ($event['freshnessVerified'] ?? false) === true && !is_string($event['canonicalTruthSha256'] ?? null)) {
        $missingCanonicalTruthDigest = true;
    }
    if (($event['type'] ?? null) === 'semantic-adaptation') {
        if (($event['workflow'] ?? null) === 'D' && ($event['triggerReason'] ?? null) === 'upstream-U06') {
            $dImmediate = true;
        }
        if (($event['workflow'] ?? null) === 'Dx' && ($event['triggerReason'] ?? null) !== 'upstream-U06') {
            $dxDelayed = true;
        }
    }
    if (($event['type'] ?? null) === 'validation' && ($event['requiresWorldArtifact'] ?? true) === false && (($event['artifactRestorations'] ?? 0) !== 0 || ($event['artifactSchema'] ?? null) !== null)) {
        $artifactDemandMismatch = true;
    }
    if (($event['type'] ?? null) === 'validation' && ($event['evidenceCategory'] ?? null) === 'final-integration' && ($event['exitCode'] ?? 1) === 0) {
        $lastSuccessfulFinalValidation[$eventKey] = $event;
    }
    if (($event['type'] ?? null) === 'integration-acceptance') {
        $validation = $lastSuccessfulFinalValidation[$eventKey] ?? null;
        if (!is_array($validation) || ($validation['treeHead'] ?? null) !== ($event['candidateHead'] ?? null) || ($event['validationHead'] ?? null) !== ($event['candidateHead'] ?? null)) {
            $acceptanceHeadMismatch = true;
        }
    }
}
$check($dImmediate, 'D does not adapt immediately at U06');
$check($dxDelayed, 'Dx does not delay the T2 semantic adaptation relative to D');
$check(!$acceptanceHeadMismatch, 'an integration acceptance does not match its exact validated tree');
$check(!$artifactDemandMismatch, 'a validation without world-artifact demand still prepared or restored an artifact');
$check(!$missingMeasuredCpu, 'a validation plan or execution lacks child-process CPU measurement');
$check(!$nonPositiveMeasuredCpu, 'a validation plan or execution has non-positive child-process CPU measurement');
$check(!$missingConstructionBoundary, 'an artifact construction lacks operation/process timing boundaries');
$check(!$unverifiedOrStaleArtifactReuse, 'an artifact reuse is unverified or stale');
$check(!$missingCanonicalTruthDigest, 'a verified artifact reuse lacks its exact-revision canonical-truth digest');
$check(!$missingRepetition, 'a workflow event lacks repetition provenance');
$check(!$failedValidationWithoutCpu, 'a failed validation has no measured CPU cost');
$check($passingSharedBaselines === $expectedRepetitions, 'passing shared baseline count differs from matrix repetitions');

if ($failures !== []) {
    fwrite(STDERR, "FAIL concurrent-development matrix artifact\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "PASS concurrent-development matrix artifact\n";
