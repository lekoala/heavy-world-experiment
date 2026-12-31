<?php

declare(strict_types=1);

/**
 * P4a synchronization-policy matrix: three task branches, upstream events
 * U01-U09 and workflows A/B/C/D plus the incomplete-impact Dx negative variant.
 * Structural counts are primary; timings are serialized laboratory evidence.
 */

require __DIR__ . '/lib.php';

$options = getopt('', ['run::', 'out::', 'repetitions::', 'workflows::', 'keep']);
$run =
    isset($options['run']) && is_string($options['run']) && $options['run'] !== ''
        ? (string) $options['run']
        : 'm' . bin2hex(random_bytes(4));
$root = dirname(__DIR__, 2);
$out =
    isset($options['out']) && is_string($options['out']) && $options['out'] !== ''
        ? (string) $options['out']
        : $root . '/benchmarks/results/concurrent-development-matrix.json';
$repetitions = isset($options['repetitions']) && is_numeric($options['repetitions'])
    ? max(1, (int) $options['repetitions'])
    : 3;
$workflowOption =
    isset($options['workflows']) && is_string($options['workflows']) && $options['workflows'] !== ''
        ? (string) $options['workflows']
        : 'A,B,C,D,Dx';
$selectedWorkflows = array_values(array_filter(array_map('trim', explode(',', $workflowOption))));
$runtime = $root . '/runtime/concurrent-development-matrix/' . $run;
$tree = $runtime . '/repo';
$corpus = require __DIR__ . '/corpus.php';
$failures = [];

function mxEvent(array &$events, string $type, string $label, array $data = []): void
{
    $events[] = array_merge(['type' => $type, 'label' => $label, 'time' => microtime(true)], $data);
}

function mxIsAncestor(string $tree, string $ancestor, string $descendant): bool
{
    return cdGit($tree, ['merge-base', '--is-ancestor', $ancestor, $descendant], true)['exitCode'] === 0;
}

function mxDropSchema(string $schema): void
{
    cdDropSchemasLike(strtr($schema, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']));
}

function mxCanonicalTruth(string $tree, string $fingerprintHash, string $run, string $runtime, array &$truth): string
{
    // Cache by exact revision as well as fingerprint. Caching by fingerprint
    // alone would assume the input perimeter being tested is complete.
    $key = cdHead($tree) . ':' . $fingerprintHash;
    if (isset($truth[$key])) {
        return $truth[$key];
    }
    $sequence = count($truth) + 1;
    $schema = 'cdm_' . $run . '_truth_' . $sequence;
    $built = cdBuildArtifact($tree, $schema, $runtime . '/truth', 'small');
    $canonical = $built['result']['canonical']['sha256'] ?? null;
    if (!is_string($canonical)) {
        throw new CdException('canonical truth construction lacks a digest');
    }
    mxDropSchema($schema);
    $truth[$key] = $canonical;
    return $canonical;
}

function mxPrepareArtifact(
    string $tree,
    array &$artifactState,
    string $run,
    string $workflow,
    string $taskId,
    string $label,
    string $runtime,
    array &$events,
    array &$canonicalTruth,
): void {
    $fingerprintStarted = microtime(true);
    $fingerprint = cdScopedFingerprint($tree);
    $fingerprintWallMs = (microtime(true) - $fingerprintStarted) * 1000;
    if (($artifactState['fingerprintHash'] ?? null) === $fingerprint['hash'] && isset($artifactState['schema'])) {
        // Freshness verification is deferred until after the workflow makespan.
        // Building independent truth here would contaminate the measured schedule
        // with verification-only artifact constructions.
        mxEvent($events, 'artifact-reuse', $label, [
            'workflow' => $workflow,
            'taskId' => $taskId,
            'schema' => $artifactState['schema'],
            'treeHead' => cdHead($tree),
            'artifactCanonicalSha256' => $artifactState['canonicalSha256'] ?? null,
            'fingerprintHash' => $fingerprint['hash'],
            'fingerprintWallMs' => $fingerprintWallMs,
            'fingerprintFiles' => $fingerprint['files'],
            'fingerprintBytes' => $fingerprint['bytes'],
            'freshnessVerified' => false,
            'fresh' => null,
        ]);
        return;
    }
    $sequence = (int) ($artifactState['sequence'] ?? 0) + 1;
    $schema = 'cdm_' . $run . '_' . strtolower($workflow) . '_' . strtolower($taskId) . '_' . $sequence;
    $built = cdBuildArtifact($tree, $schema, $runtime . '/artifacts', 'small');
    $artifactState = [
        'sequence' => $sequence,
        'schema' => $schema,
        'fingerprintHash' => $fingerprint['hash'],
        'canonicalSha256' => $built['result']['canonical']['sha256'] ?? null,
    ];
    mxEvent($events, 'artifact-construction', $label, [
        'workflow' => $workflow,
        'taskId' => $taskId,
        'schema' => $schema,
        'treeHead' => cdHead($tree),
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

function mxValidate(
    string $tree,
    string $mode,
    array &$artifactState,
    string $run,
    string $workflow,
    string $taskId,
    string $label,
    string $runtime,
    array &$events,
    array &$canonicalTruth,
    array $filterFiles = [],
    ?bool $plannedFullRun = null,
    array $context = [],
    bool $requiresWorldArtifact = true,
): array {
    if ($requiresWorldArtifact) {
        mxPrepareArtifact($tree, $artifactState, $run, $workflow, $taskId, $label, $runtime, $events, $canonicalTruth);
    }
    $validation = cdValidate(
        $tree,
        $mode,
        null,
        $requiresWorldArtifact ? $artifactState['schema'] ?? null : null,
        $runtime
        . '/validation-'
        . strtolower($workflow)
        . '-'
        . strtolower($taskId)
        . '-'
        . preg_replace('/[^a-z0-9]+/', '-', strtolower($label))
        . '.json',
        $filterFiles,
    );
    mxEvent($events, 'validation', $label, array_merge([
        'workflow' => $workflow,
        'taskId' => $taskId,
        'mode' => $mode,
        'treeHead' => cdHead($tree),
        'plannedFullRun' => $plannedFullRun,
        'requiresWorldArtifact' => $requiresWorldArtifact,
        'artifactSchema' => $requiresWorldArtifact ? $artifactState['schema'] ?? null : null,
        'artifactFingerprintHash' => $requiresWorldArtifact ? $artifactState['fingerprintHash'] ?? null : null,
        'artifactCanonicalSha256' => $requiresWorldArtifact ? $artifactState['canonicalSha256'] ?? null : null,
        'exitCode' => $validation['exitCode'],
        'tests' => $validation['tests'],
        'passed' => $validation['passed'],
        'failed' => $validation['failed'],
        'errors' => $validation['errors'],
        'failedTests' => $validation['failedTests'],
        'wallMs' => $validation['wallMs'],
        'cpuMs' => $validation['cpuMs'] ?? null,
        'artifactRestorations' => $validation['artifactRestorations'] ?? 0,
        'artifactRestorationWallMs' => $validation['artifactRestorationWallMs'] ?? 0.0,
    ], $context));
    return $validation;
}

function mxPlanRequiresWorldArtifact(array $plan): bool
{
    $worldResources = [
        'HeavyWorld\\Infra\\WorldSchema' => true,
        'HeavyWorld\\Infra\\SharedWorld' => true,
        'HeavyWorld\\Infra\\CommittedWorld' => true,
        'HeavyWorld\\Infra\\WorldCase' => true,
    ];
    foreach (is_array($plan['report']['tests'] ?? null) ? $plan['report']['tests'] : [] as $test) {
        foreach (is_array($test['resources'] ?? null) ? $test['resources'] : [] as $resource) {
            if (isset($worldResources[(string) $resource])) {
                return true;
            }
        }
    }
    return false;
}

function mxIntermediateValidation(
    string $tree,
    array &$artifactState,
    string &$evidenceBaseRef,
    string $run,
    string $workflow,
    string $taskId,
    string $label,
    string $runtime,
    array &$events,
    array &$canonicalTruth,
    array $context = [],
): array {
    $safeLabel = preg_replace('/[^a-z0-9]+/', '-', strtolower($label));
    $plan = cdPlan(
        $tree,
        $evidenceBaseRef,
        $runtime . '/plan-' . strtolower($workflow) . '-' . strtolower($taskId) . '-' . $safeLabel . '.json',
    );
    mxEvent($events, 'validation-plan', $label, array_merge([
        'workflow' => $workflow,
        'taskId' => $taskId,
        'evidenceBaseRef' => $evidenceBaseRef,
        'exitCode' => $plan['exitCode'],
        'selectedFiles' => $plan['selectedFiles'],
        'plannedTests' => $plan['plannedTests'],
        'fullRun' => $plan['fullRun'],
        'emptyReason' => $plan['emptyReason'],
        'wallMs' => $plan['wallMs'],
        'cpuMs' => $plan['cpuMs'] ?? null,
    ], $context));
    if ($plan['exitCode'] !== 0) {
        return [
            'exitCode' => $plan['exitCode'],
            'wallMs' => $plan['wallMs'],
            'tests' => 0,
            'passed' => 0,
            'failed' => 0,
            'errors' => 1,
            'failedTests' => [],
        ];
    }
    $requiresWorldArtifact = mxPlanRequiresWorldArtifact($plan);
    if ($plan['selectedFiles'] === 0) {
        $previousEvidenceBase = $evidenceBaseRef;
        $evidenceBaseRef = cdHead($tree);
        mxEvent($events, 'validation-reuse', $label, array_merge([
            'workflow' => $workflow,
            'taskId' => $taskId,
            'reason' => $plan['emptyReason'] ?? 'empty-selection',
            'evidenceBaseAdvanced' => true,
            'previousEvidenceBaseRef' => $previousEvidenceBase,
            'evidenceBaseRef' => $evidenceBaseRef,
        ], $context));
        return [
            'exitCode' => 0,
            'wallMs' => 0.0,
            'tests' => 0,
            'passed' => 0,
            'failed' => 0,
            'errors' => 0,
            'failedTests' => [],
        ];
    }
    $selectedFiles = $plan['report']['selection']['files'] ?? [];
    $validation = mxValidate(
        $tree,
        'filter',
        $artifactState,
        $run,
        $workflow,
        $taskId,
        $label,
        $runtime,
        $events,
        $canonicalTruth,
        is_array($selectedFiles) ? $selectedFiles : [],
        $plan['fullRun'],
        $context,
        $requiresWorldArtifact,
    );
    if ($validation['exitCode'] === 0) {
        $previousEvidenceBase = $evidenceBaseRef;
        $evidenceBaseRef = cdHead($tree);
        mxEvent($events, 'evidence-base-advance', $label, array_merge([
            'workflow' => $workflow,
            'taskId' => $taskId,
            'previousEvidenceBaseRef' => $previousEvidenceBase,
            'evidenceBaseRef' => $evidenceBaseRef,
        ], $context));
    }
    return $validation;
}

/** @return list<string> */
function mxImpactPaths(array $corpus, string $taskId, string $workflow): array
{
    $impact = $corpus['tasks'][$taskId]['impact'];
    if ($workflow === 'Dx' && $taskId === 'T2') {
        $impact = array_values(array_filter(
            $impact,
            static fn(string $path): bool => $path !== 'src/Domain/Inventory.php',
        ));
    }
    return $impact;
}

function mxUpstreamRelevant(array $corpus, array $event, string $taskId, string $workflow): bool
{
    if (in_array($event['class'], ['shared-infrastructure', 'artifact-schema-shape'], true)) {
        return true;
    }
    foreach (mxImpactPaths($corpus, $taskId, $workflow) as $impact) {
        foreach ($event['operations'] as $operation) {
            $file = (string) $operation['file'];
            if ($file === $impact || str_starts_with($file, rtrim($impact, '/') . '/')) {
                return true;
            }
        }
    }
    return false;
}

function mxApplyCheckpoint(
    string $tree,
    array $checkpoint,
    string $workflow,
    string $taskId,
    array &$events,
    array $context = [],
): string {
    $started = microtime(true);
    $head = cdApplyCommit($tree, $checkpoint['operations'], $checkpoint['message'], $checkpoint['id']);
    mxEvent($events, 'edit-application', $checkpoint['id'], array_merge([
        'workflow' => $workflow,
        'taskId' => $taskId,
        'evidenceCategory' => 'task-checkpoint',
        'head' => $head,
        'operations' => count($checkpoint['operations']),
        'wallMs' => (microtime(true) - $started) * 1000,
    ], $context));
    return $head;
}

function mxApplySemanticAdaptation(
    string $tree,
    array $corpus,
    string $workflow,
    string $taskId,
    string $stage,
    array &$events,
    array $context = [],
): string {
    $adaptation = $corpus['tasks']['T2']['semanticAdaptation'];
    $started = microtime(true);
    $head = cdApplyCommit($tree, $adaptation['operations'], $adaptation['message'], 'T2 semantic adaptation');
    mxEvent($events, 'semantic-adaptation', 't2-semantic-adaptation', [
        'workflow' => $workflow,
        'taskId' => $taskId,
        'stage' => $stage,
        'evidenceCategory' => 'necessary-adaptation',
        'head' => $head,
        'operations' => count($adaptation['operations']),
        'wallMs' => (microtime(true) - $started) * 1000,
    ] + $context);
    return $head;
}

function mxSemanticNegative(array $validation): bool
{
    return (
        ($validation['exitCode'] ?? 1) !== 0
        && count(array_filter($validation['failedTests'] ?? [], static fn(string $testId): bool => str_contains(
            $testId,
            'stock_movement_report.test.php',
        ))) > 0
    );
}

function mxSynchronizeTask(
    string $tree,
    array $corpus,
    string $workflow,
    int $repetition,
    string $taskId,
    array &$taskState,
    string $upstreamHead,
    string $label,
    string $reason,
    string $run,
    string $runtime,
    array &$events,
    array &$canonicalTruth,
): array {
    cdCheckoutNewBranch($tree, $taskState[$taskId]['branch'], $taskState[$taskId]['branch']);
    if (mxIsAncestor($tree, $upstreamHead, 'HEAD')) {
        $taskState[$taskId]['pendingUpstream'] = [];
        mxEvent($events, 'synchronization-skip', $label, [
            'repetition' => $repetition,
            'workflow' => $workflow,
            'taskId' => $taskId,
            'reason' => $reason,
            'upstreamHead' => $upstreamHead,
            'alreadyContained' => true,
        ]);
        return ['clean' => true, 'conflictedFiles' => [], 'validation' => null];
    }
    $pending = $taskState[$taskId]['pendingUpstream'];
    $relevant = false;
    $classes = [];
    foreach ($corpus['upstream'] as $event) {
        if (in_array($event['id'], $pending, true)) {
            $classes[] = $event['class'];
            $relevant = $relevant || mxUpstreamRelevant($corpus, $event, $taskId, $workflow);
        }
    }
    $resolution = [];
    if ($taskId === 'T1') {
        $resolution = array_merge($corpus['tasks']['T1']['textualResolution'], ['taskSide' => 'ours']);
    }
    $started = microtime(true);
    $merge = cdMerge($tree, $upstreamHead, 'Matrix synchronization: ' . $label, $resolution);
    $wallMs = (microtime(true) - $started) * 1000;
    mxEvent($events, 'synchronization', $label, [
        'repetition' => $repetition,
        'workflow' => $workflow,
        'taskId' => $taskId,
        'reason' => $reason,
        'integrationCandidate' => false,
        'upstreamEvents' => $pending,
        'upstreamClasses' => array_values(array_unique($classes)),
        'impactRelevant' => $relevant,
        'clean' => $merge['clean'],
        'conflictedFiles' => $merge['conflictedFiles'],
        'resolvedFiles' => $merge['conflictedFiles'],
        'head' => $merge['head'],
        'wallMs' => $wallMs,
    ]);
    $category = $relevant ? 'sync-impact-relevant' : 'sync-impact-unrelated';
    $validation = mxIntermediateValidation(
        $tree,
        $taskState[$taskId]['artifactState'],
        $taskState[$taskId]['evidenceBaseRef'],
        $run,
        $workflow,
        $taskId,
        $label,
        $runtime,
        $events,
        $canonicalTruth,
        [
            'evidenceCategory' => $category,
            'repetition' => $repetition,
            'trigger' => 'synchronization',
            'upstreamEvents' => $pending,
            'upstreamClasses' => array_values(array_unique($classes)),
            'impactRelevant' => $relevant,
        ],
    );
    if ($taskId === 'T2' && !$taskState[$taskId]['adapted'] && mxSemanticNegative($validation)) {
        mxApplySemanticAdaptation($tree, $corpus, $workflow, $taskId, 'development', $events, [
            'triggerReason' => $reason,
            'repetition' => $repetition,
            'upstreamEvents' => $pending,
        ]);
        $taskState[$taskId]['adapted'] = true;
        $validation = mxIntermediateValidation(
            $tree,
            $taskState[$taskId]['artifactState'],
            $taskState[$taskId]['evidenceBaseRef'],
            $run,
            $workflow,
            $taskId,
            $label . '-after-adaptation',
            $runtime,
            $events,
            $canonicalTruth,
            [
                'evidenceCategory' => 'necessary-adaptation-validation',
                'repetition' => $repetition,
                'trigger' => 'semantic-adaptation',
                'upstreamEvents' => $pending,
                'upstreamClasses' => array_values(array_unique($classes)),
                'impactRelevant' => true,
            ],
        );
    }
    if (($validation['exitCode'] ?? 1) !== 0) {
        throw new CdException(
            'Unexpected intermediate validation failure in ' . $workflow . ' ' . $taskId . ' at ' . $label,
        );
    }
    $taskState[$taskId]['pendingUpstream'] = [];
    return ['clean' => $merge['clean'], 'conflictedFiles' => $merge['conflictedFiles'], 'validation' => $validation];
}

function mxValidationScope(array $event): string
{
    return $event['mode'] === 'full' || ($event['plannedFullRun'] ?? false) === true ? 'full-suite' : 'subset';
}

function mxMedian(array $values): float
{
    sort($values);
    $count = count($values);
    if ($count === 0) {
        return 0.0;
    }
    $middle = intdiv($count, 2);
    if (($count % 2) === 1) {
        return (float) $values[$middle];
    }
    return ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
}

function mxSummarize(
    string $workflow,
    int $repetition,
    array $events,
    float $started,
    float $wallMs,
    array $tasks,
): array {
    $owned = array_values(array_filter(
        $events,
        static fn(array $event): bool => (
            ($event['workflow'] ?? null) === $workflow
            && ($event['repetition'] ?? null) === $repetition
        ),
    ));
    $count = static fn(string $type): int => count(array_filter(
        $owned,
        static fn(array $event): bool => $event['type'] === $type,
    ));
    $sum = static function (string $type, string $field = 'wallMs') use ($owned): float {
        $total = 0.0;
        foreach ($owned as $event) {
            if ($event['type'] === $type) {
                $total += (float) ($event[$field] ?? 0.0);
            }
        }
        return $total;
    };
    $validations = array_values(array_filter($owned, static fn(array $event): bool => $event['type'] === 'validation'));
    $tests = array_sum(array_map(static fn(array $event): int => (int) $event['tests'], $validations));
    $categories = [];
    foreach ($validations as $validation) {
        $category = (string) ($validation['evidenceCategory'] ?? 'unclassified');
        if (!isset($categories[$category])) {
            $categories[$category] = ['executions' => 0, 'tests' => 0, 'wallMs' => 0.0];
        }
        $categories[$category]['executions']++;
        $categories[$category]['tests'] += (int) $validation['tests'];
        $categories[$category]['wallMs'] += (float) $validation['wallMs'];
        $categories[$category]['cpuMs'] =
            ($categories[$category]['cpuMs'] ?? 0.0) + (float) ($validation['cpuMs'] ?? 0.0);
    }
    $byUpstreamClass = [];
    foreach ($validations as $validation) {
        foreach ((array) ($validation['upstreamClasses'] ?? []) as $class) {
            if (!isset($byUpstreamClass[$class])) {
                $byUpstreamClass[$class] = ['executions' => 0, 'tests' => 0];
            }
            $byUpstreamClass[$class]['executions']++;
            $byUpstreamClass[$class]['tests'] += (int) $validation['tests'];
        }
    }
    $firstValidation = $validations[0] ?? null;
    $firstDefect = null;
    foreach ($validations as $validation) {
        if ((int) $validation['exitCode'] !== 0) {
            $firstDefect = $validation;
            break;
        }
    }
    $integrationTimes = [];
    foreach ($owned as $event) {
        if ($event['type'] === 'integration-acceptance') {
            $integrationTimes[$event['taskId']] = ((float) $event['time'] - $started) * 1000;
        }
    }
    $finalValidations = array_values(array_filter(
        $validations,
        static fn(array $event): bool => ($event['evidenceCategory'] ?? null) === 'final-integration',
    ));
    return [
        'workflow' => $workflow,
        'repetition' => $repetition,
        'synchronizations' => count(array_filter(
            $owned,
            static fn(array $event): bool => (
                $event['type'] === 'synchronization'
                && !($event['integrationCandidate'] ?? false)
            ),
        )),
        'integrationSynchronizations' => count(array_filter(
            $owned,
            static fn(array $event): bool => (
                $event['type'] === 'synchronization'
                && ($event['integrationCandidate'] ?? false)
            ),
        )),
        'cleanMerges' => count(array_filter(
            $owned,
            static fn(array $event): bool => $event['type'] === 'synchronization' && $event['clean'],
        )),
        'textualConflicts' => count(array_filter(
            $owned,
            static fn(array $event): bool => $event['type'] === 'synchronization' && !$event['clean'],
        )),
        'conflictResolutionApplications' => array_sum(array_map(static fn(array $event): int => $event['type']
            === 'synchronization'
                ? count($event['resolvedFiles'] ?? [])
                : 0, $owned)),
        'selectionComputations' => $count('validation-plan'),
        'validationExecutions' => count($validations),
        'worldArtifactValidations' => count(array_filter(
            $validations,
            static fn(array $event): bool => ($event['requiresWorldArtifact'] ?? true) === true,
        )),
        'noWorldArtifactValidations' => count(array_filter(
            $validations,
            static fn(array $event): bool => ($event['requiresWorldArtifact'] ?? true) === false,
        )),
        'selectiveRunnerInvocations' => count(array_filter($validations, static fn(array $event): bool => in_array(
            $event['mode'],
            ['changed', 'filter'],
            true,
        ))),
        'fullRunnerInvocations' => count(array_filter(
            $validations,
            static fn(array $event): bool => $event['mode'] === 'full',
        )),
        'subsetValidationExecutions' => count(array_filter(
            $validations,
            static fn(array $event): bool => mxValidationScope($event) === 'subset',
        )),
        'fullSuiteValidationExecutions' => count(array_filter(
            $validations,
            static fn(array $event): bool => mxValidationScope($event) === 'full-suite',
        )),
        'executedTests' => $tests,
        'emptyPlanReuseDecisions' => $count('validation-reuse'),
        'validationWorkByCategory' => $categories,
        'validationWorkByUpstreamClass' => $byUpstreamClass,
        'artifactConstructions' => $count('artifact-construction'),
        'artifactReuses' => $count('artifact-reuse'),
        'verifiedFreshArtifactReuses' => count(array_filter(
            $owned,
            static fn(array $event): bool => (
                $event['type'] === 'artifact-reuse'
                && ($event['freshnessVerified'] ?? false) === true
                && ($event['fresh'] ?? false) === true
            ),
        )),
        'verifiedStaleArtifactReuses' => count(array_filter(
            $owned,
            static fn(array $event): bool => (
                $event['type'] === 'artifact-reuse'
                && ($event['freshnessVerified'] ?? false) === true
                && ($event['fresh'] ?? true) === false
            ),
        )),
        'failedIntegrationCandidates' => count(array_filter(
            $finalValidations,
            static fn(array $event): bool => (int) $event['exitCode'] !== 0,
        )),
        'candidateVerdictInvalidations' => $count('candidate-verdict-invalidation'),
        'invalidatedFinalValidationExecutions' => count(array_filter(
            $finalValidations,
            static fn(array $event): bool => ($event['verdictOutcome'] ?? null) === 'invalidated-by-u09',
        )),
        'semanticAdaptations' => $count('semantic-adaptation'),
        'selectionWallMs' => $sum('validation-plan'),
        'selectionCpuMs' => array_sum(array_map(static fn(array $event): float => $event['type'] === 'validation-plan'
            ? (float) ($event['cpuMs'] ?? 0.0)
            : 0.0, $owned)),
        'validationWallMs' => $sum('validation'),
        'validationCpuMs' => array_sum(array_map(static fn(array $event): float => $event['type'] === 'validation'
            ? (float) ($event['cpuMs'] ?? 0.0)
            : 0.0, $owned)),
        'artifactConstructionWallMs' => $sum('artifact-construction'),
        'artifactConstructionProcessWallMs' => $sum('artifact-construction', 'processWallMs'),
        'artifactRestorations' => array_sum(array_map(static fn(array $event): int => $event['type'] === 'validation'
            ? (int) ($event['artifactRestorations'] ?? 0)
            : 0, $owned)),
        'artifactRestorationWallMs' => array_sum(array_map(static fn(array $event): float => $event['type']
            === 'validation'
                ? (float) ($event['artifactRestorationWallMs'] ?? 0.0)
                : 0.0, $owned)),
        'artifactFingerprintWallMs' => array_sum(array_map(static fn(array $event): float => in_array(
            $event['type'],
            ['artifact-construction', 'artifact-reuse'],
            true,
        )
                ? (float) ($event['fingerprintWallMs'] ?? 0.0)
                : 0.0, $owned)),
        'synchronizationWallMs' => $sum('synchronization'),
        'timeToFirstExecutableVerdictMs' => $firstValidation === null
            ? null
            : ((float) $firstValidation['time'] - $started) * 1000,
        'timeToFirstDefectVerdictMs' => $firstDefect === null ? null : ((float) $firstDefect['time'] - $started) * 1000,
        'timeToSuccessfulIntegration' => $integrationTimes,
        'serializedMakespanMs' => $wallMs,
        'finalIntegration' => [
            'tasksAccepted' => count($integrationTimes),
            'finalValidationExecutions' => count($finalValidations),
            'tests' => array_sum(array_map(static fn(array $event): int => (int) $event['tests'], $finalValidations)),
            'allAcceptedTasks' => count($integrationTimes) === 3,
        ],
    ];
}

function mxAggregate(array $summaries): array
{
    if ($summaries === []) {
        return [];
    }
    $aggregateValue = static function (array $values) use (&$aggregateValue): mixed {
        $nonNull = array_values(array_filter($values, static fn(mixed $value): bool => $value !== null));
        if ($nonNull === []) {
            return null;
        }
        if (count(array_filter($nonNull, 'is_numeric')) === count($nonNull)) {
            return mxMedian(array_map(static fn(mixed $value): float => (float) $value, $nonNull));
        }
        if (count(array_filter($nonNull, 'is_array')) === count($nonNull)) {
            $keys = [];
            foreach ($nonNull as $value) {
                foreach (array_keys($value) as $key) {
                    $keys[$key] = true;
                }
            }
            $result = [];
            foreach (array_keys($keys) as $key) {
                $result[$key] = $aggregateValue(array_map(
                    static fn(array $value): mixed => $value[$key] ?? null,
                    $nonNull,
                ));
            }
            return $result;
        }
        return $nonNull[0];
    };
    $keys = [];
    foreach ($summaries as $summary) {
        foreach (array_keys($summary) as $key) {
            $keys[$key] = true;
        }
    }
    $result = [];
    foreach (array_keys($keys) as $key) {
        $result[$key] = $aggregateValue(array_map(
            static fn(array $summary): mixed => $summary[$key] ?? null,
            $summaries,
        ));
    }
    $result['repetitions'] = count($summaries);
    return $result;
}

function mxVerifyArtifactReuseEvents(
    string $tree,
    array &$events,
    int $startIndex,
    string $run,
    string $runtime,
    array &$canonicalTruth,
): void {
    for ($i = $startIndex; $i < count($events); $i++) {
        if (($events[$i]['type'] ?? null) !== 'artifact-reuse') {
            continue;
        }
        $hash = (string) ($events[$i]['fingerprintHash'] ?? '');
        if ($hash === '') {
            continue;
        }
        $treeHead = (string) ($events[$i]['treeHead'] ?? '');
        if ($treeHead === '') {
            throw new CdException('artifact reuse lacks the tree head needed for deferred freshness verification');
        }
        $truthKey = $treeHead . ':' . $hash;
        if (!isset($canonicalTruth[$truthKey])) {
            cdGit($tree, ['checkout', '--quiet', '--detach', $treeHead]);
            mxCanonicalTruth($tree, $hash, $run, $runtime, $canonicalTruth);
        }
        $events[$i]['freshnessVerified'] = true;
        $events[$i]['canonicalTruthSha256'] = $canonicalTruth[$truthKey];
        $events[$i]['fresh'] = ($events[$i]['artifactCanonicalSha256'] ?? null) === $canonicalTruth[$truthKey];
    }
}

function mxRunUnconditionalArtifactControl(
    string $tree,
    string $baseRef,
    string $run,
    string $runtime,
    array $corpus,
    array &$events,
    array &$canonicalTruth,
): array {
    $branch = 'mx-negative-unconditional';
    cdCheckoutNewBranch($tree, $branch, $baseRef);
    $schema = 'cdm_' . $run . '_negative_unconditional_1';
    $built = cdBuildArtifact($tree, $schema, $runtime . '/negative-control', 'small');
    $artifactCanonical = $built['result']['canonical']['sha256'] ?? null;
    if (!is_string($artifactCanonical)) {
        throw new CdException('unconditional artifact control lacks an initial canonical digest');
    }
    $results = [];
    foreach (['U04', 'U08', 'U09'] as $eventId) {
        $event = null;
        foreach ($corpus['upstream'] as $candidate) {
            if ($candidate['id'] === $eventId) {
                $event = $candidate;
                break;
            }
        }
        if ($event === null) {
            throw new CdException('unknown negative-control upstream event ' . $eventId);
        }
        cdApplyCommit($tree, $event['operations'], $event['message'], $eventId);
        $fingerprint = cdScopedFingerprint($tree);
        $truthCanonical = mxCanonicalTruth($tree, $fingerprint['hash'], $run, $runtime, $canonicalTruth);
        $jsonPath = $runtime . '/negative-' . strtolower($eventId) . '.json';
        // The smoke test only exercises service-level order placement. It is
        // deliberately narrow: it can pass while the reused artifact is stale.
        $smoke = cdRun(
            [
                'php',
                'vendor/bin/kaly-tests',
                'run',
                '--bootstrap=vendor/autoload.php',
                '--tests=tests/Integration',
                '--filter=#^tests/Integration/orders\\.test\\.php::a valid order is created with its total$#',
                '--json=' . $jsonPath,
            ],
            $tree,
            [
                'HEAVY_WORLD_PROFILE' => 'small',
                'HEAVY_WORLD_STRATEGY' => 'c',
                'HEAVY_WORLD_REFERENCE_ARTIFACT_SCHEMA' => $schema,
            ],
        );
        $report = [];
        if (is_file($jsonPath)) {
            $decoded = json_decode((string) file_get_contents($jsonPath), true);
            if (is_array($decoded)) {
                $report = $decoded;
            }
        }
        $totals = is_array($report['totals'] ?? null) ? $report['totals'] : [];
        $result = [
            'upstreamEventId' => $eventId,
            'artifactFingerprintIgnored' => true,
            'currentFingerprintHash' => $fingerprint['hash'],
            'staleAgainstIndependentCanonicalTruth' => $artifactCanonical !== $truthCanonical,
            'smokeExitCode' => $smoke['exitCode'],
            'smokeTests' => (int) ($totals['expected'] ?? 0),
            'smokePassed' => (int) ($totals['passed'] ?? 0),
            'smokeWallMs' => $smoke['wallMs'],
        ];
        $results[$eventId] = $result;
        mxEvent(
            $events,
            'negative-control-unconditional-artifact-reuse',
            'unconditional-' . strtolower($eventId),
            $result
            + [
                'workflow' => 'negative-control',
                'repetition' => 0,
            ],
        );
    }
    return [
        'artifactSchema' => $schema,
        'events' => $results,
        'allStale' =>
            count(array_filter(
                $results,
                static fn(array $result): bool => !$result['staleAgainstIndependentCanonicalTruth'],
            )) === 0,
        'allSmokePassed' =>
            count(array_filter(
                $results,
                static fn(array $result): bool => (
                    $result['smokeExitCode'] !== 0
                    || $result['smokeTests'] !== 1
                    || $result['smokePassed'] !== 1
                ),
            )) === 0,
    ];
}

function mxRunWorkflow(
    string $workflow,
    int $repetition,
    string $baseRef,
    string $run,
    string $runtime,
    string $tree,
    array $corpus,
    array &$events,
    array &$canonicalTruth,
    array &$failures,
): array {
    $started = microtime(true);
    $workflowEventsStart = count($events);
    $upstreamBranch = 'mx-' . strtolower($workflow) . '-r' . $repetition . '-upstream';
    cdCheckoutNewBranch($tree, $upstreamBranch, $baseRef);
    $taskIds = ['T1', 'T2', 'T3'];
    $taskState = [];
    foreach ($taskIds as $taskId) {
        $branch = 'mx-' . strtolower($workflow) . '-r' . $repetition . '-' . strtolower($taskId);
        cdCheckoutNewBranch($tree, $branch, $baseRef);
        $taskState[$taskId] = [
            'branch' => $branch,
            'active' => true,
            'adapted' => false,
            'artifactState' => [],
            'evidenceBaseRef' => $baseRef,
            'pendingUpstream' => [],
        ];
    }

    $applyCheckpoint = static function (int $index) use (
        $tree,
        $corpus,
        $workflow,
        $repetition,
        $taskIds,
        &$taskState,
        $run,
        $runtime,
        &$events,
        &$canonicalTruth,
    ): void {
        foreach ($taskIds as $taskId) {
            if (!$taskState[$taskId]['active']) {
                continue;
            }
            cdCheckoutNewBranch($tree, $taskState[$taskId]['branch'], $taskState[$taskId]['branch']);
            $checkpoint = $corpus['tasks'][$taskId]['checkpoints'][$index];
            mxApplyCheckpoint($tree, $checkpoint, $workflow, $taskId, $events, ['repetition' => $repetition]);
            $validation = mxIntermediateValidation(
                $tree,
                $taskState[$taskId]['artifactState'],
                $taskState[$taskId]['evidenceBaseRef'],
                $run,
                $workflow,
                $taskId,
                $checkpoint['id'],
                $runtime,
                $events,
                $canonicalTruth,
                [
                    'evidenceCategory' => 'necessary-task-checkpoint',
                    'trigger' => 'task-checkpoint',
                    'repetition' => $repetition,
                ],
            );
            if (($validation['exitCode'] ?? 1) !== 0) {
                throw new CdException(
                    'Unexpected checkpoint validation failure in ' . $workflow . ' ' . $taskId . ' at ' . $checkpoint['id'],
                );
            }
        }
    };

    $checkpointSync = static function (string $reason) use (
        $workflow,
        $repetition,
        $tree,
        $corpus,
        $taskIds,
        &$taskState,
        $upstreamBranch,
        $run,
        $runtime,
        &$events,
        &$canonicalTruth,
    ): void {
        if (!in_array($workflow, ['C', 'D', 'Dx'], true)) {
            return;
        }
        $upstreamHead = trim(cdGit($tree, ['rev-parse', $upstreamBranch])['stdout']);
        foreach ($taskIds as $taskId) {
            if ($taskState[$taskId]['active']) {
                mxSynchronizeTask(
                    $tree,
                    $corpus,
                    $workflow,
                    $repetition,
                    $taskId,
                    $taskState,
                    $upstreamHead,
                    strtolower($taskId) . '-' . $reason,
                    $reason,
                    $run,
                    $runtime,
                    $events,
                    $canonicalTruth,
                );
            }
        }
    };

    $commitUpstream = static function (string $id) use (
        $tree,
        $corpus,
        $workflow,
        $repetition,
        $upstreamBranch,
        $taskIds,
        &$taskState,
        $run,
        $runtime,
        &$events,
        &$canonicalTruth,
    ): string {
        $event = null;
        foreach ($corpus['upstream'] as $candidate) {
            if ($candidate['id'] === $id) {
                $event = $candidate;
                break;
            }
        }
        if ($event === null) {
            throw new CdException('Unknown upstream event ' . $id);
        }
        cdCheckoutNewBranch($tree, $upstreamBranch, $upstreamBranch);
        $startedCommit = microtime(true);
        $head = cdApplyCommit($tree, $event['operations'], $event['message'], $id);
        mxEvent($events, 'upstream-commit', $id, [
            'workflow' => $workflow,
            'repetition' => $repetition,
            'upstreamEventId' => $id,
            'class' => $event['class'],
            'head' => $head,
            'wallMs' => (microtime(true) - $startedCommit) * 1000,
        ]);
        foreach ($taskIds as $taskId) {
            if ($taskState[$taskId]['active']) {
                $taskState[$taskId]['pendingUpstream'][] = $id;
            }
        }
        foreach ($taskIds as $taskId) {
            if (!$taskState[$taskId]['active']) {
                continue;
            }
            $immediate =
                $workflow === 'A'
                || in_array($workflow, ['D', 'Dx'], true) && mxUpstreamRelevant($corpus, $event, $taskId, $workflow);
            if ($immediate) {
                mxSynchronizeTask(
                    $tree,
                    $corpus,
                    $workflow,
                    $repetition,
                    $taskId,
                    $taskState,
                    $head,
                    strtolower($taskId) . '-after-' . strtolower($id),
                    'upstream-' . $id,
                    $run,
                    $runtime,
                    $events,
                    $canonicalTruth,
                );
            }
        }
        return $head;
    };

    // Frozen interleaving: checkpoint one, U01/U02, checkpoint two,
    // U03-U05, checkpoint three, then U06-U08 before integration.
    $applyCheckpoint(0);
    $commitUpstream('U01');
    $commitUpstream('U02');
    $applyCheckpoint(1);
    $checkpointSync('after-checkpoint-two');
    $commitUpstream('U03');
    $commitUpstream('U04');
    $commitUpstream('U05');
    $checkpointSync('before-checkpoint-three');
    $applyCheckpoint(2);
    $commitUpstream('U06');
    $commitUpstream('U07');
    $commitUpstream('U08');

    $u09Injected = false;
    $upstreamHeads = ['U09' => null];
    foreach ($taskIds as $taskId) {
        $attempt = 0;
        while ($taskState[$taskId]['active']) {
            $attempt++;
            $targetHead = trim(cdGit($tree, ['rev-parse', $upstreamBranch])['stdout']);
            $candidateBranch =
                'mx-'
                . strtolower($workflow)
                . '-r'
                . $repetition
                . '-'
                . strtolower($taskId)
                . '-candidate-'
                . $attempt;
            cdCheckoutNewBranch($tree, $candidateBranch, $targetHead);
            $resolution = [];
            if ($taskId === 'T1') {
                $resolution = array_merge($corpus['tasks']['T1']['textualResolution'], ['taskSide' => 'theirs']);
            }
            $mergeStarted = microtime(true);
            $merge = cdMerge(
                $tree,
                $taskState[$taskId]['branch'],
                'Integrate ' . $taskId . ' candidate attempt ' . $attempt,
                $resolution,
            );
            mxEvent($events, 'synchronization', strtolower($taskId) . '-integration-' . $attempt, [
                'workflow' => $workflow,
                'repetition' => $repetition,
                'taskId' => $taskId,
                'reason' => 'integration-candidate',
                'integrationCandidate' => true,
                'upstreamEvents' => [],
                'upstreamClasses' => [],
                'impactRelevant' => true,
                'clean' => $merge['clean'],
                'conflictedFiles' => $merge['conflictedFiles'],
                'resolvedFiles' => $merge['conflictedFiles'],
                'head' => $merge['head'],
                'wallMs' => (microtime(true) - $mergeStarted) * 1000,
            ]);
            $validation = mxValidate(
                $tree,
                'full',
                $taskState[$taskId]['artifactState'],
                $run,
                $workflow,
                $taskId,
                strtolower($taskId) . '-candidate-' . $attempt,
                $runtime,
                $events,
                $canonicalTruth,
                [],
                true,
                [
                    'evidenceCategory' => 'final-integration',
                    'trigger' => 'integration-candidate',
                    'repetition' => $repetition,
                ],
            );
            if ($taskId === 'T2' && mxSemanticNegative($validation)) {
                mxApplySemanticAdaptation($tree, $corpus, $workflow, $taskId, 'integration', $events, [
                    'triggerReason' => 'integration-candidate',
                    'repetition' => $repetition,
                    'upstreamEvents' => [],
                ]);
                $validation = mxValidate(
                    $tree,
                    'full',
                    $taskState[$taskId]['artifactState'],
                    $run,
                    $workflow,
                    $taskId,
                    strtolower($taskId) . '-candidate-' . $attempt . '-adapted',
                    $runtime,
                    $events,
                    $canonicalTruth,
                    [],
                    true,
                    [
                        'evidenceCategory' => 'final-integration',
                        'trigger' => 'integration-candidate-after-adaptation',
                        'repetition' => $repetition,
                    ],
                );
            }
            if ($validation['exitCode'] !== 0) {
                $failures[] =
                    $workflow . ' ' . $taskId . ' candidate validation failed without a frozen adaptation path';
                break;
            }
            $validatedHead = cdHead($tree);

            if (!$u09Injected) {
                for ($eventIndex = count($events) - 1; $eventIndex >= 0; $eventIndex--) {
                    if (($events[$eventIndex]['type'] ?? null) === 'validation') {
                        $events[$eventIndex]['verdictOutcome'] = 'invalidated-by-u09';
                        break;
                    }
                }
                mxEvent($events, 'candidate-verdict-invalidation', 'u09-invalidates-first-candidate', [
                    'workflow' => $workflow,
                    'repetition' => $repetition,
                    'taskId' => $taskId,
                    'candidateHead' => cdHead($tree),
                    'reason' => 'U09 changes the exact integration candidate and artifact fingerprint after validation; the prior verdict is rejected rather than reused',
                ]);
                $u09Head = $commitUpstream('U09');
                $upstreamHeads['U09'] = $u09Head;
                $u09Injected = true;
                continue;
            }

            $candidateHead = cdHead($tree);
            cdGit($tree, ['checkout', '--quiet', $upstreamBranch]);
            $acceptStarted = microtime(true);
            cdGit($tree, ['merge', '--ff-only', '--quiet', $candidateHead]);
            mxEvent($events, 'integration-acceptance', strtolower($taskId) . '-accepted', [
                'workflow' => $workflow,
                'repetition' => $repetition,
                'taskId' => $taskId,
                'candidateHead' => $candidateHead,
                'validationHead' => $validatedHead,
                'validationTests' => $validation['tests'],
                'validationPassed' => $validation['passed'],
                'wallMs' => (microtime(true) - $acceptStarted) * 1000,
            ]);
            $taskState[$taskId]['active'] = false;
        }
    }

    if (!$u09Injected) {
        $failures[] = $workflow . ' never injected U09 after a successful candidate verdict';
    }
    foreach ($taskIds as $taskId) {
        if ($taskState[$taskId]['active']) {
            $failures[] = $workflow . ' did not integrate ' . $taskId;
        }
    }
    $wallMs = (microtime(true) - $started) * 1000;
    mxVerifyArtifactReuseEvents($tree, $events, $workflowEventsStart, $run, $runtime, $canonicalTruth);
    for ($i = $workflowEventsStart; $i < count($events); $i++) {
        if (($events[$i]['repetition'] ?? null) === null) {
            $events[$i]['repetition'] = $repetition;
        }
    }
    $summary = mxSummarize(
        $workflow,
        $repetition,
        array_slice($events, $workflowEventsStart),
        $started,
        $wallMs,
        $taskState,
    );
    $summary['finalIntegration']['treeHash'] = trim(cdGit($tree, ['rev-parse', $upstreamBranch . '^{tree}'])['stdout']);
    return $summary;
}

$exitCode = 0;

try {
    cdRemoveTree($runtime);
    if (!mkdir($runtime, 0777, true) && !is_dir($runtime)) {
        throw new CdException('Cannot create matrix runtime');
    }
    $baseRef = trim(cdGit($root, ['rev-parse', 'HEAD'])['stdout']);
    cdCloneFixture($root, $tree, $baseRef);

    $events = [];
    $canonicalTruth = [];
    $workflowRepetitions = [];
    $reportWorkflows = [];
    foreach ($selectedWorkflows as $workflow) {
        if (!in_array($workflow, ['A', 'B', 'C', 'D', 'Dx'], true)) {
            throw new CdException('Unknown workflow ' . $workflow);
        }
        $workflowRepetitions[$workflow] = $workflow === 'Dx' ? 1 : $repetitions;
    }

    for ($repetition = 1; $repetition <= $repetitions; $repetition++) {
        // One verified full baseline per repetition is shared workflow input and
        // deliberately excluded from comparative workflow cost summaries.
        $baselineArtifact = [];
        cdCheckoutNewBranch($tree, 'mx-shared-baseline', $baseRef);
        $baselineValidation = mxValidate(
            $tree,
            'full',
            $baselineArtifact,
            $run,
            'shared',
            'base',
            'baseline-r' . $repetition,
            $runtime,
            $events,
            $canonicalTruth,
            [],
            true,
            [
                'evidenceCategory' => 'shared-baseline',
                'repetition' => $repetition,
            ],
        );
        if (($baselineValidation['exitCode'] ?? 1) !== 0) {
            $failures[] = 'shared baseline validation failed for repetition ' . $repetition;
            continue;
        }
        foreach ($selectedWorkflows as $workflow) {
            if ($repetition > $workflowRepetitions[$workflow]) {
                continue;
            }
            $summary = mxRunWorkflow(
                $workflow,
                $repetition,
                $baseRef,
                $run,
                $runtime,
                $tree,
                $corpus,
                $events,
                $canonicalTruth,
                $failures,
            );
            $reportWorkflows[$workflow]['repetitionSummaries'][] = $summary;
        }
    }

    $unconditionalArtifactControl = mxRunUnconditionalArtifactControl(
        $tree,
        $baseRef,
        $run,
        $runtime,
        $corpus,
        $events,
        $canonicalTruth,
    );

    $workflowResults = [];
    foreach ($reportWorkflows ?? [] as $workflow => $result) {
        $summaries = $result['repetitionSummaries'] ?? [];
        $workflowResults[$workflow] = [
            'validComparisonWorkflow' => $workflow !== 'Dx',
            'negativeVariant' => $workflow === 'Dx',
            'repetitions' => count($summaries),
            'median' => mxAggregate($summaries),
            'repetitionSummaries' => $summaries,
        ];
    }

    foreach (['A', 'B', 'C', 'D'] as $workflow) {
        if (!isset($workflowResults[$workflow])) {
            continue;
        }
        foreach ($workflowResults[$workflow]['repetitionSummaries'] as $summary) {
            $label = $workflow . ' repetition ' . (string) ($summary['repetition'] ?? '?');
            if ((float) ($summary['finalIntegration']['tasksAccepted'] ?? 0) !== 3.0) {
                $failures[] = $label . ' did not accept all three tasks';
            }
            if ((float) ($summary['verifiedFreshArtifactReuses'] ?? -1) !== (float) ($summary['artifactReuses'] ?? -2)) {
                $failures[] = $label . ' has artifact reuse without completed independent freshness verification';
            }
            if ((float) ($summary['verifiedStaleArtifactReuses'] ?? 1) !== 0.0) {
                $failures[] = $label . ' has verified stale artifact reuse';
            }
            if ((float) ($summary['candidateVerdictInvalidations'] ?? 0) < 1.0) {
                $failures[] = $label . ' lacks the U09 candidate-verdict invalidation control';
            }
        }
    }

    $comparisonWorkflows = ['A', 'B', 'C', 'D'];
    $finalTreeEquality = [
        'workflows' => $comparisonWorkflows,
        'repetitions' => [],
        'complete' => true,
        'allEqual' => true,
    ];
    for ($repetition = 1; $repetition <= $repetitions; $repetition++) {
        $treeHashes = [];
        $completeRepetition = true;
        foreach ($comparisonWorkflows as $workflow) {
            $treeHash = null;
            foreach ($workflowResults[$workflow]['repetitionSummaries'] ?? [] as $summary) {
                if (($summary['repetition'] ?? null) !== $repetition) {
                    continue;
                }
                $candidate = $summary['finalIntegration']['treeHash'] ?? null;
                if (is_string($candidate) && preg_match('/^[0-9a-f]{40}$/', $candidate) === 1) {
                    $treeHash = $candidate;
                }
                break;
            }
            if ($treeHash === null) {
                $completeRepetition = false;
                break;
            }
            $treeHashes[$workflow] = $treeHash;
        }
        $repetitionEqual = $completeRepetition && count(array_unique(array_values($treeHashes))) === 1;
        $finalTreeEquality['repetitions'][] = [
            'repetition' => $repetition,
            'treeHashes' => $treeHashes,
            'complete' => $completeRepetition,
            'allEqual' => $repetitionEqual,
        ];
        if (!$completeRepetition) {
            $finalTreeEquality['complete'] = false;
        }
        if (!$repetitionEqual) {
            $finalTreeEquality['allEqual'] = false;
        }
    }
    if ($finalTreeEquality['complete'] && !$finalTreeEquality['allEqual']) {
        $failures[] = 'final integration Git trees differ across valid workflows';
    }
    if (isset($workflowResults['D'], $workflowResults['Dx'])) {
        $dImmediate = false;
        $dxDelayed = false;
        foreach ($events as $event) {
            if (($event['type'] ?? null) !== 'semantic-adaptation') {
                continue;
            }
            if (($event['workflow'] ?? null) === 'D' && ($event['triggerReason'] ?? null) === 'upstream-U06') {
                $dImmediate = true;
            }
            if (($event['workflow'] ?? null) === 'Dx' && ($event['triggerReason'] ?? null) !== 'upstream-U06') {
                $dxDelayed = true;
            }
        }
        if (!$dImmediate || !$dxDelayed) {
            $failures[] = 'impact negative variant does not discriminate immediate D from delayed Dx semantic adaptation';
        }
    }
    if (!$unconditionalArtifactControl['allStale'] || !$unconditionalArtifactControl['allSmokePassed']) {
        $failures[] = 'unconditional artifact-reuse negative control did not preserve the stale-artifact/smoke-pass discrimination';
    }
    foreach ($events as $event) {
        if (
            ($event['type'] ?? null) === 'integration-acceptance'
            && ($event['validationHead'] ?? null) !== ($event['candidateHead'] ?? null)
        ) {
            $failures[] = 'integration acceptance does not exactly match its final validation tree';
        }
    }

    $report = [
        'experiment' => 'concurrent-development',
        'phase' => 'P4a evidence-maintenance synchronization matrix',
        'protocolVersion' => $corpus['protocolVersion'] . '-matrix-2',
        'run' => $run,
        'matrix' => true,
        'probe' => false,
        'medianRepetitions' => $repetitions,
        'notADevelopmentReworkMeasurement' => true,
        'meta' => cdMeta($root, __DIR__ . '/corpus.php'),
        'generatedAt' => gmdate('c'),
        'baseRef' => $baseRef,
        'measurementBoundary' => 'structural counts are primary; wall timings are serialized local laboratory evidence. Artifact preparation is limited to validation scopes whose planned tests require a world resource. Artifact construction wall uses the worker-reported construction operation boundary (excluding canonical/business verification, as in Moving World); raw events retain full process wall and the serialized makespan includes all process overhead. Artifact reuse freshness is verified after each workflow makespan against canonical truth independently built at the reused revision, outside both artifact-operation cost and comparative timing. Validation and selection CPU are PHP child-process user+system time; database work remains represented by structural execution counts rather than timing attribution.',
        'workCategorization' => [
            'necessary' => 'task checkpoints, declared-impact synchronization and semantic-adaptation validation',
            'potentiallyRedundant' => 'synchronization validation whose frozen upstream impact does not intersect the task manifest',
            'finalIntegration' => 'exact-tree full validation of integration candidates; this guarantee is never reusable after upstream change',
        ],
        'workflows' => $workflowResults,
        'finalTreeEquality' => $finalTreeEquality,
        'negativeControls' => [
            'unconditionalArtifactReuse' => $unconditionalArtifactControl,
            'candidateVerdictInvalidation' => 'U09 is injected immediately after the first successful integration-candidate validation and that verdict is rejected rather than reused',
            'semanticImpactVariant' => 'Dx removes the declared T2 Inventory impact; the run is valid only when semantic adaptation is delayed relative to D',
            'exactTreeFinalValidation' => 'every integration acceptance is checked against the exact tree head validated immediately before acceptance',
        ],
        'events' => $events,
        'failures' => array_values(array_unique($failures)),
        'successful' => array_values(array_unique($failures)) === [],
    ];
    cdWriteJson($out, $report);
    if ($report['successful']) {
        echo "PASS concurrent-development matrix\n";
    } else {
        fwrite(STDERR, "FAIL concurrent-development matrix\n - " . implode("\n - ", $report['failures']) . "\n");
        $exitCode = 1;
    }
} catch (Throwable $error) {
    $report = [
        'experiment' => 'concurrent-development',
        'phase' => 'P4a evidence-maintenance synchronization matrix',
        'run' => $run,
        'matrix' => true,
        'successful' => false,
        'failures' => array_merge($failures, [$error::class . ': ' . $error->getMessage()]),
    ];
    cdWriteJson($out, $report);
    fwrite(STDERR, 'FAIL concurrent-development matrix: ' . $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    cdDropSchemasForRun('cdm', $run);
    if (!isset($options['keep'])) {
        cdRemoveTree($runtime);
    }
}

exit($exitCode);
