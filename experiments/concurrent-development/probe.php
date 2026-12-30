<?php

declare(strict_types=1);

/**
 * Small P4a harness-mechanics probe: one task, two synchronization workflows,
 * one serialized run. This probe validates the measurement path only; it is
 * not a median and not evidence for a workflow recommendation.
 */

require __DIR__ . '/lib.php';

$options = getopt('', ['run::', 'out::', 'keep']);
$run = isset($options['run']) && is_string($options['run']) && $options['run'] !== ''
    ? (string) $options['run']
    : 'p' . bin2hex(random_bytes(4));
$root = dirname(__DIR__, 2);
$out = isset($options['out']) && is_string($options['out']) && $options['out'] !== ''
    ? (string) $options['out']
    : $root . '/benchmarks/results/concurrent-development-probe.json';
$runtime = $root . '/runtime/concurrent-development-probe/' . $run;
$tree = $runtime . '/repo';
$corpus = require __DIR__ . '/corpus.php';
$failures = [];

function probeEvent(array &$events, string $type, string $label, array $data = []): void
{
    $events[] = array_merge(['type' => $type, 'label' => $label], $data);
}

function probePrepareArtifact(string $tree, array &$artifactState, string $run, string $workflow, string $label, string $runtime, array &$events): void
{
    $fingerprintStarted = microtime(true);
    $fingerprint = cdScopedFingerprint($tree);
    $fingerprintWallMs = (microtime(true) - $fingerprintStarted) * 1000;
    if (($artifactState['fingerprintHash'] ?? null) === $fingerprint['hash'] && isset($artifactState['schema'])) {
        probeEvent($events, 'artifact-reuse', $label, [
            'workflow' => $workflow,
            'schema' => $artifactState['schema'],
            'fingerprintHash' => $fingerprint['hash'],
            'fingerprintWallMs' => $fingerprintWallMs,
            'fingerprintFiles' => $fingerprint['files'],
            'fingerprintBytes' => $fingerprint['bytes'],
        ]);
        return;
    }
    $sequence = (int) ($artifactState['sequence'] ?? 0) + 1;
    $schema = 'cdp_' . $run . '_' . strtolower($workflow) . '_' . $sequence;
    $built = cdBuildArtifact($tree, $schema, $runtime . '/artifacts', 'small');
    $artifactState = [
        'sequence' => $sequence,
        'schema' => $schema,
        'fingerprintHash' => $fingerprint['hash'],
        'canonicalSha256' => $built['result']['canonical']['sha256'] ?? null,
    ];
    probeEvent($events, 'artifact-construction', $label, [
        'workflow' => $workflow,
        'schema' => $schema,
        'wallMs' => (float) ($built['result']['constructionMs'] ?? $built['wallMs']),
        'processWallMs' => $built['wallMs'],
        'constructionCpuMs' => $built['result']['constructionCpuMs'] ?? null,
        'seedSqlCount' => $built['result']['seedSqlCount'] ?? null,
        'snapshotSqlCount' => $built['result']['snapshotSqlCount'] ?? null,
        'canonicalSha256' => $artifactState['canonicalSha256'],
        'fingerprintHash' => $fingerprint['hash'],
        'fingerprintWallMs' => $fingerprintWallMs,
        'fingerprintFiles' => $fingerprint['files'],
        'fingerprintBytes' => $fingerprint['bytes'],
    ]);
}

function probeValidate(string $tree, string $mode, ?string $changedRef, array &$artifactState, string $run, string $workflow, string $label, string $runtime, array &$events, array $filterFiles = [], ?bool $plannedFullRun = null): array
{
    probePrepareArtifact($tree, $artifactState, $run, $workflow, $label, $runtime, $events);
    $validation = cdValidate(
        $tree,
        $mode,
        $changedRef,
        $artifactState['schema'],
        $runtime . '/validation-' . strtolower($workflow) . '-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($label)) . '.json',
        $filterFiles,
    );
    probeEvent($events, 'validation', $label, [
        'workflow' => $workflow,
        'mode' => $mode,
        'plannedFullRun' => $plannedFullRun,
        'artifactSchema' => $artifactState['schema'] ?? null,
        'artifactFingerprintHash' => $artifactState['fingerprintHash'] ?? null,
        'artifactCanonicalSha256' => $artifactState['canonicalSha256'] ?? null,
        'exitCode' => $validation['exitCode'],
        'tests' => $validation['tests'],
        'passed' => $validation['passed'],
        'failed' => $validation['failed'],
        'errors' => $validation['errors'],
        'wallMs' => $validation['wallMs'],
    ]);
    return $validation;
}

function probeIntermediateValidation(string $tree, array &$artifactState, string &$evidenceBaseRef, string $run, string $workflow, string $label, string $runtime, array &$events): array
{
    $safeLabel = preg_replace('/[^a-z0-9]+/', '-', strtolower($label));
    $plan = cdPlan($tree, $evidenceBaseRef, $runtime . '/plan-' . strtolower($workflow) . '-' . $safeLabel . '.json');
    probeEvent($events, 'validation-plan', $label, [
        'workflow' => $workflow,
        'evidenceBaseRef' => $evidenceBaseRef,
        'exitCode' => $plan['exitCode'],
        'selectedFiles' => $plan['selectedFiles'],
        'plannedTests' => $plan['plannedTests'],
        'fullRun' => $plan['fullRun'],
        'emptyReason' => $plan['emptyReason'],
        'wallMs' => $plan['wallMs'],
    ]);
    if ($plan['exitCode'] !== 0) {
        return [
            'exitCode' => $plan['exitCode'],
            'wallMs' => $plan['wallMs'],
            'tests' => 0,
            'passed' => 0,
            'failed' => 0,
            'errors' => 1,
        ];
    }
    if ($plan['selectedFiles'] === 0) {
        $previousEvidenceBase = $evidenceBaseRef;
        $evidenceBaseRef = cdHead($tree);
        probeEvent($events, 'validation-reuse', $label, [
            'workflow' => $workflow,
            'reason' => $plan['emptyReason'] ?? 'empty-selection',
            'evidenceBaseAdvanced' => true,
            'previousEvidenceBaseRef' => $previousEvidenceBase,
            'evidenceBaseRef' => $evidenceBaseRef,
        ]);
        return [
            'exitCode' => 0,
            'wallMs' => 0.0,
            'tests' => 0,
            'passed' => 0,
            'failed' => 0,
            'errors' => 0,
        ];
    }
    $selectedFiles = $plan['report']['selection']['files'] ?? [];
    $validation = probeValidate($tree, 'filter', null, $artifactState, $run, $workflow, $label, $runtime, $events, is_array($selectedFiles) ? $selectedFiles : [], $plan['fullRun']);
    if ($validation['exitCode'] === 0) {
        $previousEvidenceBase = $evidenceBaseRef;
        $evidenceBaseRef = cdHead($tree);
        probeEvent($events, 'evidence-base-advance', $label, [
            'workflow' => $workflow,
            'previousEvidenceBaseRef' => $previousEvidenceBase,
            'evidenceBaseRef' => $evidenceBaseRef,
        ]);
    }
    return $validation;
}

function probeApplyCheckpoint(string $tree, array $checkpoint, array &$events, string $workflow): string
{
    $started = microtime(true);
    $head = cdApplyCommit($tree, $checkpoint['operations'], $checkpoint['message'], $checkpoint['id']);
    probeEvent($events, 'edit-application', $checkpoint['id'], [
        'workflow' => $workflow,
        'head' => $head,
        'operations' => count($checkpoint['operations']),
        'wallMs' => (microtime(true) - $started) * 1000,
    ]);
    return $head;
}

function probeSync(string $tree, string $sourceRef, string $label, array &$events, string $workflow): array
{
    $started = microtime(true);
    $merge = cdMerge($tree, $sourceRef, 'Probe synchronization: ' . $label);
    probeEvent($events, 'synchronization', $label, [
        'workflow' => $workflow,
        'clean' => $merge['clean'],
        'conflictedFiles' => $merge['conflictedFiles'],
        'wallMs' => (microtime(true) - $started) * 1000,
    ]);
    return $merge;
}

function probeSummarize(string $workflow, array $events, float $wallMs, array $finalValidation): array
{
    $count = static fn (string $type): int => count(array_filter($events, static fn (array $event): bool => $event['workflow'] === $workflow && $event['type'] === $type));
    $sumWall = static function (string $type) use ($events, $workflow): float {
        $total = 0.0;
        foreach ($events as $event) {
            if ($event['workflow'] === $workflow && $event['type'] === $type) {
                $total += (float) ($event['wallMs'] ?? 0.0);
            }
        }
        return $total;
    };
    $tests = 0;
    foreach ($events as $event) {
        if ($event['workflow'] === $workflow && $event['type'] === 'validation') {
            $tests += (int) $event['tests'];
        }
    }
    $fullSuiteTests = (int) $finalValidation['tests'];
    $isFullSuiteScope = static function (array $event) use ($fullSuiteTests): bool {
        return $event['type'] === 'validation'
            && (
                $event['mode'] === 'full'
                || ($event['plannedFullRun'] ?? false) === true
                || (int) $event['tests'] === $fullSuiteTests
            );
    };
    return [
        'workflow' => $workflow,
        'synchronizations' => $count('synchronization'),
        'cleanMerges' => count(array_filter($events, static fn (array $event): bool => $event['workflow'] === $workflow && $event['type'] === 'synchronization' && $event['clean'])),
        'textualConflicts' => count(array_filter($events, static fn (array $event): bool => $event['workflow'] === $workflow && $event['type'] === 'synchronization' && !$event['clean'])),
        'editApplications' => $count('edit-application'),
        'validationExecutions' => $count('validation'),
        'selectionComputations' => $count('validation-plan'),
        'emptyPlanReuseDecisions' => $count('validation-reuse'),
        'selectiveRunnerInvocations' => count(array_filter($events, static fn (array $event): bool => $event['workflow'] === $workflow && $event['type'] === 'validation' && in_array($event['mode'], ['changed', 'filter'], true))),
        'fullRunnerInvocations' => count(array_filter($events, static fn (array $event): bool => $event['workflow'] === $workflow && $event['type'] === 'validation' && $event['mode'] === 'full')),
        'subsetValidationExecutions' => count(array_filter($events, static fn (array $event): bool => $event['workflow'] === $workflow && $event['type'] === 'validation' && !$isFullSuiteScope($event))),
        'fullSuiteValidationExecutions' => count(array_filter($events, static fn (array $event): bool => $event['workflow'] === $workflow && $isFullSuiteScope($event))),
        'executedTests' => $tests,
        'artifactConstructions' => $count('artifact-construction'),
        'artifactReuses' => $count('artifact-reuse'),
        'artifactFreshnessVerification' => [
            'performed' => false,
            'staleReuses' => null,
            'boundary' => 'artifact reuse is accepted by the correct scoped fingerprint; this probe does not build an independent fresh canonical ground truth for reused artifacts',
        ],
        'selectionWallMs' => $sumWall('validation-plan'),
        'validationWallMs' => $sumWall('validation'),
        'artifactConstructionWallMs' => $sumWall('artifact-construction'),
        'artifactFingerprintWallMs' => array_sum(array_map(static fn (array $event): float => $event['workflow'] === $workflow && in_array($event['type'], ['artifact-construction', 'artifact-reuse'], true) ? (float) ($event['fingerprintWallMs'] ?? 0.0) : 0.0, $events)),
        'synchronizationWallMs' => $sumWall('synchronization'),
        'serializedMakespanMs' => $wallMs,
        'finalValidation' => [
            'exitCode' => $finalValidation['exitCode'],
            'tests' => $finalValidation['tests'],
            'passed' => $finalValidation['passed'],
            'failed' => $finalValidation['failed'],
            'errors' => $finalValidation['errors'],
        ],
    ];
}

$exitCode = 0;

try {
    cdRemoveTree($runtime);
    if (!mkdir($runtime, 0777, true) && !is_dir($runtime)) {
        throw new CdException('Cannot create probe runtime');
    }
    $baseRef = trim(cdGit($root, ['rev-parse', 'HEAD'])['stdout']);
    cdCloneFixture($root, $tree, $baseRef);

    // The selective evidence-base contract starts from verified base evidence.
    // This precondition is shared workflow input, so it is deliberately outside
    // the per-workflow cost summaries.
    $events = [];
    $baseArtifactState = [];
    $baseValidation = probeValidate($tree, 'full', null, $baseArtifactState, $run, 'shared', 'base-full-validation', $runtime, $events);
    if ($baseValidation['exitCode'] !== 0) {
        throw new CdException('base validation failed; selective probe evidence has no verified baseline');
    }

    $upstreamEvents = [];
    foreach ($corpus['upstream'] as $event) {
        if (in_array($event['id'], ['U01', 'U04', 'U09'], true)) {
            $upstreamEvents[$event['id']] = $event;
        }
    }
    if (array_keys($upstreamEvents) !== ['U01', 'U04', 'U09']) {
        throw new CdException('Probe upstream subset is incomplete');
    }

    cdCheckoutNewBranch($tree, 'probe-upstream', $baseRef);
    $upstreamHeads = [];
    foreach (['U01', 'U04', 'U09'] as $id) {
        $event = $upstreamEvents[$id];
        $upstreamHeads[$id] = cdApplyCommit($tree, $event['operations'], $event['message'], 'probe upstream ' . $id);
        probeEvent($events, 'upstream-commit', $id, ['workflow' => 'shared', 'head' => $upstreamHeads[$id]]);
    }

    $task = $corpus['tasks']['T3'];
    $workflowResults = [];
    foreach (['continuous', 'pinned'] as $workflow) {
        $workflowStarted = microtime(true);
        $artifactState = [];
        $evidenceBaseRef = $baseRef;
        cdCheckoutNewBranch($tree, 'probe-' . $workflow, $baseRef);
        $checkpoints = $task['checkpoints'];

        probeApplyCheckpoint($tree, $checkpoints[0], $events, $workflow);
        probeIntermediateValidation($tree, $artifactState, $evidenceBaseRef, $run, $workflow, 'checkpoint-1', $runtime, $events);

        if ($workflow === 'continuous') {
            probeSync($tree, $upstreamHeads['U01'], 'sync-u01', $events, $workflow);
            probeIntermediateValidation($tree, $artifactState, $evidenceBaseRef, $run, $workflow, 'after-u01-sync', $runtime, $events);
        }

        probeApplyCheckpoint($tree, $checkpoints[1], $events, $workflow);
        probeIntermediateValidation($tree, $artifactState, $evidenceBaseRef, $run, $workflow, 'checkpoint-2', $runtime, $events);

        if ($workflow === 'continuous') {
            probeSync($tree, $upstreamHeads['U04'], 'sync-u04', $events, $workflow);
            probeIntermediateValidation($tree, $artifactState, $evidenceBaseRef, $run, $workflow, 'after-u04-sync', $runtime, $events);
        }

        probeApplyCheckpoint($tree, $checkpoints[2], $events, $workflow);
        probeIntermediateValidation($tree, $artifactState, $evidenceBaseRef, $run, $workflow, 'checkpoint-3', $runtime, $events);

        if ($workflow === 'continuous') {
            probeSync($tree, $upstreamHeads['U09'], 'sync-u09', $events, $workflow);
            probeIntermediateValidation($tree, $artifactState, $evidenceBaseRef, $run, $workflow, 'after-u09-sync', $runtime, $events);
        } else {
            probeSync($tree, $upstreamHeads['U09'], 'final-sync-u01-u04-u09', $events, $workflow);
        }

        $finalValidation = probeValidate($tree, 'full', null, $artifactState, $run, $workflow, 'final-full-validation', $runtime, $events);
        $wallMs = (microtime(true) - $workflowStarted) * 1000;
        $workflowResults[$workflow] = probeSummarize($workflow, $events, $wallMs, $finalValidation);
        $workflowResults[$workflow]['head'] = cdHead($tree);
        if ($finalValidation['exitCode'] !== 0) {
            $failures[] = $workflow . ' final integration validation failed';
        }
    }

    if ($workflowResults['continuous']['finalValidation']['tests'] !== $workflowResults['pinned']['finalValidation']['tests']) {
        $failures[] = 'workflow final validation scopes differ';
    }
    if ($workflowResults['continuous']['validationExecutions'] <= $workflowResults['pinned']['validationExecutions']) {
        $failures[] = 'probe does not discriminate validation repetition between workflows';
    }
    if ($workflowResults['continuous']['artifactConstructions'] <= $workflowResults['pinned']['artifactConstructions']) {
        $failures[] = 'probe does not discriminate artifact reconstruction between workflows';
    }

    $report = [
        'experiment' => 'concurrent-development',
        'phase' => 'P4a evidence-maintenance mechanics probe',
        'protocolVersion' => $corpus['protocolVersion'],
        'run' => $run,
        'probe' => true,
        'singleRun' => true,
        'notAWorkflowRecommendation' => true,
        'meta' => cdMeta($root, __DIR__ . '/corpus.php'),
        'generatedAt' => gmdate('c'),
        'baseRef' => $baseRef,
        'baselineEvidence' => [
            'exitCode' => $baseValidation['exitCode'],
            'tests' => $baseValidation['tests'],
            'passed' => $baseValidation['passed'],
        ],
        'task' => 'T3',
        'upstreamSubset' => ['U01', 'U04', 'U09'],
        'measurementBoundary' => 'structural counts are primary; validation wall times are local process wall times, artifact construction wall uses the Moving World worker construction boundary, and fingerprint wall is recorded separately',
        'workflows' => $workflowResults,
        'events' => $events,
        'failures' => $failures,
        'successful' => $failures === [],
    ];
    cdWriteJson($out, $report);
    if ($failures !== []) {
        fwrite(STDERR, "FAIL concurrent-development probe\n - " . implode("\n - ", $failures) . "\n");
        $exitCode = 1;
    } else {
        echo "PASS concurrent-development probe\n";
    }
} catch (Throwable $error) {
    $report = [
        'experiment' => 'concurrent-development',
        'phase' => 'P4a evidence-maintenance mechanics probe',
        'run' => $run,
        'probe' => true,
        'singleRun' => true,
        'successful' => false,
        'failures' => array_merge($failures, [$error::class . ': ' . $error->getMessage()]),
    ];
    cdWriteJson($out, $report);
    fwrite(STDERR, "FAIL concurrent-development probe: " . $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    cdDropSchemasForRun('cdp', $run);
    if (!isset($options['keep'])) {
        cdRemoveTree($runtime);
    }
}

exit($exitCode);
