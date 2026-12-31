<?php

declare(strict_types=1);

/** Structural assertions for the committed P4a qualification/probe artifacts. */

$qualificationPath = $argv[1] ?? dirname(__DIR__) . '/benchmarks/results/concurrent-development-qualification.json';
$probePath = $argv[2] ?? dirname(__DIR__) . '/benchmarks/results/concurrent-development-probe.json';
$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$qualification = json_decode((string) file_get_contents($qualificationPath), true);
$probe = json_decode((string) file_get_contents($probePath), true);
$check(is_array($qualification), 'qualification artifact is not valid JSON');
$check(is_array($probe), 'probe artifact is not valid JSON');
if (!is_array($qualification) || !is_array($probe)) {
    fwrite(STDERR, "FAIL concurrent-development artifact\n");
    exit(1);
}

$check(($qualification['qualified'] ?? false) === true, 'corpus qualification did not pass');
$check(($qualification['failures'] ?? ['missing']) === [], 'corpus qualification contains failures');
$check(($qualification['textualConflict']['merge']['clean'] ?? true) === false, 'U05+T1 textual conflict missing');
$check(in_array('src/Domain/OrderService.php', $qualification['textualConflict']['merge']['conflictedFiles'] ?? [], true), 'U05+T1 conflict is not in OrderService');
$check(($qualification['textualConflict']['validation']['exitCode'] ?? 1) === 0, 'U05+T1 frozen resolution does not pass');
$check(($qualification['semanticConflict']['merge']['clean'] ?? false) === true, 'U06+T2 merge is not textually clean');
$check(($qualification['semanticConflict']['beforeAdaptation']['exitCode'] ?? 0) !== 0, 'U06+T2 semantic negative control does not fail');
$check(count(array_filter($qualification['semanticConflict']['beforeAdaptation']['failedTests'] ?? [], static fn (string $testId): bool => str_contains($testId, 'stock_movement_report.test.php'))) > 0, 'U06+T2 negative control does not fail the task acceptance evidence');
$check(($qualification['semanticConflict']['afterAdaptation']['exitCode'] ?? 1) === 0, 'U06+T2 adaptation does not pass');
$invalidation = $qualification['postValidationInvalidation']['invalidation'] ?? [];
$check(($invalidation['headChanged'] ?? false) === true, 'U09 does not change the candidate head');
$check(($invalidation['artifactFingerprintChanged'] ?? false) === true, 'U09 does not invalidate the artifact fingerprint');
$check(($invalidation['priorVerdictReusable'] ?? true) === false, 'prior candidate verdict is incorrectly reusable after U09');
$check(($qualification['finalIntegratedCandidate']['validation']['exitCode'] ?? 1) === 0, 'final integrated candidate does not pass');
$check(($qualification['presentationSelectionProbe']['selectedFiles'] ?? null) === ['tests/Integration/presentation.test.php'], 'U02 does not select only presentation evidence');
$check(($qualification['presentationSelectionProbe']['fullRun'] ?? true) === false, 'U02 selection widens to a full run');

foreach (['qualification' => $qualification, 'probe' => $probe] as $artifactName => $artifact) {
    $check(is_string($artifact['meta']['php'] ?? null), $artifactName . ' artifact lacks pinned PHP metadata');
    $check(is_string($artifact['meta']['postgresql'] ?? null), $artifactName . ' artifact lacks pinned PostgreSQL metadata');
    $check(is_string($artifact['meta']['dependencies']['lekoala/kaly-tests'] ?? null), $artifactName . ' artifact lacks pinned kaly-tests metadata');
    $check(is_string($artifact['meta']['corpusSha256'] ?? null), $artifactName . ' artifact lacks corpus hash metadata');
    $check(($artifact['meta']['workerCount'] ?? null) === 1, $artifactName . ' artifact lacks pinned worker-count metadata');
    $check(($artifact['meta']['profile'] ?? null) === 'small', $artifactName . ' artifact lacks pinned profile metadata');
    $check(($artifact['meta']['testSuite'] ?? null) === 'tests/Integration', $artifactName . ' artifact lacks pinned test-suite metadata');
}
$check(($qualification['meta']['corpusSha256'] ?? null) === ($probe['meta']['corpusSha256'] ?? 'mismatch'), 'qualification and probe artifacts use different corpus revisions');

$check(($probe['probe'] ?? false) === true, 'probe artifact is not labelled as a probe');
$check(($probe['singleRun'] ?? false) === true, 'probe artifact is not labelled as a single run');
$check(($probe['successful'] ?? false) === true, 'probe did not pass');
$check(($probe['baselineEvidence']['exitCode'] ?? 1) === 0, 'probe lacks a passing full baseline validation');
$check(($probe['baselineEvidence']['tests'] ?? 0) > 0, 'probe baseline validation has no tests');
$continuous = $probe['workflows']['continuous'] ?? [];
$pinned = $probe['workflows']['pinned'] ?? [];
foreach (['continuous' => $continuous, 'pinned' => $pinned] as $name => $workflow) {
    $final = $workflow['finalValidation'] ?? [];
    $check(($final['exitCode'] ?? 1) === 0, $name . ' final validation failed');
    $check(($final['tests'] ?? 0) === ($final['passed'] ?? -1), $name . ' final validation has non-passing tests');
    $freshness = $workflow['artifactFreshnessVerification'] ?? [];
    $check(($freshness['performed'] ?? true) === false, $name . ' claims independent artifact freshness verification');
    $check(array_key_exists('staleReuses', $freshness) && $freshness['staleReuses'] === null, $name . ' reports an unmeasured stale artifact reuse count');
    $check(!array_key_exists('staleArtifactReuses', $workflow), $name . ' uses the obsolete hard-coded stale artifact reuse field');
}
$check(($continuous['finalValidation']['tests'] ?? 0) === ($pinned['finalValidation']['tests'] ?? -1), 'workflow final validation scopes differ');
$check(($continuous['validationExecutions'] ?? 0) > ($pinned['validationExecutions'] ?? PHP_INT_MAX), 'probe does not discriminate validation repetition');
$check(($continuous['artifactConstructions'] ?? 0) > ($pinned['artifactConstructions'] ?? PHP_INT_MAX), 'probe does not discriminate artifact reconstruction');
$check(($continuous['emptyPlanReuseDecisions'] ?? 0) >= 1, 'probe lacks an empty-plan reuse control');
$check(($continuous['selectiveRunnerInvocations'] ?? 0) === 5, 'continuous selective runner invocation count changed');
$check(($continuous['fullRunnerInvocations'] ?? 0) === 1, 'continuous full runner invocation count changed');
$check(($continuous['subsetValidationExecutions'] ?? 0) === 3, 'continuous subset-scope validation count changed');
$check(($continuous['fullSuiteValidationExecutions'] ?? 0) === 3, 'continuous full-suite-scope validation count changed');
$check(($pinned['selectiveRunnerInvocations'] ?? 0) === 3, 'pinned selective runner invocation count changed');
$check(($pinned['fullRunnerInvocations'] ?? 0) === 1, 'pinned full runner invocation count changed');
$check(($pinned['subsetValidationExecutions'] ?? 0) === 2, 'pinned subset-scope validation count changed');
$check(($pinned['fullSuiteValidationExecutions'] ?? 0) === 2, 'pinned full-suite-scope validation count changed');

if ($failures !== []) {
    fwrite(STDERR, "FAIL concurrent-development artifact\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "PASS concurrent-development artifact\n";
