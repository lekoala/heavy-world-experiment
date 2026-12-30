<?php

declare(strict_types=1);

/**
 * Independent corpus qualification for the P4a evidence-maintenance probe.
 * This is not a workflow measurement: it proves that the frozen mechanical
 * corpus discriminates textual conflicts, semantic compatibility, artifact
 * freshness and exact-tree validation evidence before any matrix is run.
 */

require __DIR__ . '/lib.php';

$options = getopt('', ['run::', 'out::', 'keep']);
$run = isset($options['run']) && is_string($options['run']) && $options['run'] !== ''
    ? (string) $options['run']
    : 'q' . bin2hex(random_bytes(4));
$root = dirname(__DIR__, 2);
$out = isset($options['out']) && is_string($options['out']) && $options['out'] !== ''
    ? (string) $options['out']
    : $root . '/benchmarks/results/concurrent-development-qualification.json';
$runtime = $root . '/runtime/concurrent-development/' . $run;
$tree = $runtime . '/repo';
$corpus = require __DIR__ . '/corpus.php';
$failures = [];
$report = [
    'experiment' => 'concurrent-development',
    'phase' => 'P4a corpus qualification — no workflow economics measured',
    'protocolVersion' => $corpus['protocolVersion'],
    'run' => $run,
    'probe' => true,
    'meta' => cdMeta($root, __DIR__ . '/corpus.php'),
    'generatedAt' => gmdate('c'),
];

function qualificationFailure(array &$failures, string $message): void
{
    $failures[] = $message;
    fwrite(STDERR, "qualification failure: {$message}\n");
}

/** @return array{artifact:array<string,mixed>,validation:array<string,mixed>,fingerprint:array<string,mixed>} */
function qualifiedFullValidation(string $tree, string $schema, string $runtime, string $label): array
{
    $artifact = cdBuildArtifact($tree, $schema, $runtime . '/artifacts', 'small');
    $validation = cdValidate($tree, 'full', null, $schema, $runtime . '/validation-' . $label . '.json');
    cdDropSchemasLike($schema);
    return [
        'artifact' => [
            'schema' => $schema,
            'wallMs' => $artifact['wallMs'],
            'canonicalSha256' => $artifact['result']['canonical']['sha256'] ?? null,
        ],
        'validation' => [
            'exitCode' => $validation['exitCode'],
            'wallMs' => $validation['wallMs'],
            'tests' => $validation['tests'],
            'passed' => $validation['passed'],
            'failed' => $validation['failed'],
            'errors' => $validation['errors'],
            'failedTests' => $validation['failedTests'],
            'outputTail' => substr($validation['output'], -1200),
        ],
        'fingerprint' => cdScopedFingerprint($tree),
    ];
}

$exitCode = 0;

try {
    cdRemoveTree($runtime);
    if (!mkdir($runtime, 0777, true) && !is_dir($runtime)) {
        throw new CdException('Cannot create concurrent-development runtime');
    }
    $baseRef = trim(cdGit($root, ['rev-parse', 'HEAD'])['stdout']);
    cdCloneFixture($root, $tree, $baseRef);
    $baseFingerprint = cdScopedFingerprint($tree);
    $baseQualified = qualifiedFullValidation($tree, 'cdq_' . $run . '_base', $runtime, 'base');
    $baseCanonical = $baseQualified['artifact']['canonicalSha256'];
    $report['base'] = [
        'ref' => $baseRef,
        'fingerprint' => $baseFingerprint,
        'validation' => $baseQualified['validation'],
    ];
    if ($baseQualified['validation']['exitCode'] !== 0) {
        qualificationFailure($failures, 'base validation fails before corpus application');
    }

    cdCheckoutNewBranch($tree, 'upstream', $baseRef);
    $previousFingerprint = $baseFingerprint;
    $previousCanonical = $baseCanonical;
    $upstreamHeads = [];
    $upstreamResults = [];
    $presentationSelectionProbe = null;
    foreach ($corpus['upstream'] as $index => $event) {
        $id = $event['id'];
        $upstreamHeads[$id] = cdApplyCommit($tree, $event['operations'], $event['message'], $id);
        $qualified = qualifiedFullValidation($tree, 'cdq_' . $run . '_u' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT), $runtime, strtolower($id));
        $fingerprintChanged = $qualified['fingerprint']['hash'] !== $previousFingerprint['hash'];
        $canonicalChanged = $qualified['artifact']['canonicalSha256'] !== $previousCanonical;
        $previousFingerprint = $qualified['fingerprint'];
        $previousCanonical = $qualified['artifact']['canonicalSha256'];
        $result = [
            'id' => $id,
            'class' => $event['class'],
            'head' => $upstreamHeads[$id],
            'validation' => $qualified['validation'],
            'artifactFingerprintChanged' => $fingerprintChanged,
            'artifactCanonicalChanged' => $canonicalChanged,
        ];
        $upstreamResults[] = $result;
        if ($id === 'U02') {
            $plan = cdPlan($tree, $upstreamHeads['U01'], $runtime . '/plan-u02-selection.json');
            $selectedFiles = $plan['report']['selection']['files'] ?? [];
            $presentationSelectionProbe = [
                'exitCode' => $plan['exitCode'],
                'selectedFiles' => $selectedFiles,
                'plannedTests' => $plan['plannedTests'],
                'fullRun' => $plan['fullRun'],
                'wallMs' => $plan['wallMs'],
            ];
            if ($plan['exitCode'] !== 0 || $plan['fullRun'] || $selectedFiles !== ['tests/Integration/presentation.test.php']) {
                qualificationFailure($failures, 'U02 does not select the narrow presentation evidence');
            }
        }
        if ($qualified['validation']['exitCode'] !== 0) {
            qualificationFailure($failures, $id . ' upstream validation failed');
        }
        if (isset($event['expectation']['artifactFingerprintChanged']) && $fingerprintChanged !== $event['expectation']['artifactFingerprintChanged']) {
            qualificationFailure($failures, $id . ' artifact fingerprint discrimination mismatch');
        }
        if (isset($event['expectation']['artifactCanonicalChanged']) && $canonicalChanged !== $event['expectation']['artifactCanonicalChanged']) {
            qualificationFailure($failures, $id . ' canonical artifact discrimination mismatch');
        }
    }
    $report['upstream'] = $upstreamResults;
    $report['presentationSelectionProbe'] = $presentationSelectionProbe;

    $taskHeads = [];
    $taskResults = [];
    foreach ($corpus['tasks'] as $taskId => $task) {
        cdCheckoutNewBranch($tree, strtolower($taskId), $baseRef);
        $checkpointResults = [];
        foreach ($task['checkpoints'] as $index => $checkpoint) {
            $head = cdApplyCommit($tree, $checkpoint['operations'], $checkpoint['message'], $checkpoint['id']);
            $qualified = qualifiedFullValidation($tree, 'cdq_' . $run . '_' . strtolower(str_replace('.', '_', $checkpoint['id'])), $runtime, strtolower(str_replace('.', '-', $checkpoint['id'])));
            $checkpointResults[] = [
                'id' => $checkpoint['id'],
                'head' => $head,
                'validation' => $qualified['validation'],
            ];
            if ($qualified['validation']['exitCode'] !== 0) {
                qualificationFailure($failures, $checkpoint['id'] . ' task checkpoint validation failed');
            }
        }
        $taskHeads[$taskId] = cdHead($tree);
        $taskResults[$taskId] = ['label' => $task['label'], 'checkpoints' => $checkpointResults, 'finalHead' => $taskHeads[$taskId]];
    }
    $report['tasks'] = $taskResults;

    cdCheckoutNewBranch($tree, 't1-u05-integration', $taskHeads['T1']);
    $textualResolution = array_merge($corpus['tasks']['T1']['textualResolution'], ['taskSide' => 'ours']);
    $textualMerge = cdMerge($tree, $upstreamHeads['U05'], 'Merge U05 into T1 with frozen resolution', $textualResolution);
    $textualQualified = qualifiedFullValidation($tree, 'cdq_' . $run . '_t1u05', $runtime, 't1-u05');
    $report['textualConflict'] = [
        'merge' => $textualMerge,
        'validation' => $textualQualified['validation'],
    ];
    if ($textualMerge['clean'] || !in_array('src/Domain/OrderService.php', $textualMerge['conflictedFiles'], true)) {
        qualificationFailure($failures, 'U05+T1 did not produce the expected OrderService textual conflict');
    }
    if ($textualQualified['validation']['exitCode'] !== 0) {
        qualificationFailure($failures, 'U05+T1 frozen resolution validation failed');
    }

    cdCheckoutNewBranch($tree, 't2-u06-integration', $taskHeads['T2']);
    $semanticMerge = cdMerge($tree, $upstreamHeads['U06'], 'Merge U06 into T2 before semantic adaptation');
    $semanticBefore = qualifiedFullValidation($tree, 'cdq_' . $run . '_t2u06a', $runtime, 't2-u06-before');
    $semanticNegativeFailed = $semanticBefore['validation']['exitCode'] !== 0
        && count(array_filter(
            $semanticBefore['validation']['failedTests'],
            static fn (string $testId): bool => str_contains($testId, 'stock_movement_report.test.php'),
        )) > 0;
    $adaptation = $corpus['tasks']['T2']['semanticAdaptation'];
    $adaptationHead = cdApplyCommit($tree, $adaptation['operations'], $adaptation['message'], 'T2 semantic adaptation');
    $semanticAfter = qualifiedFullValidation($tree, 'cdq_' . $run . '_t2u06b', $runtime, 't2-u06-after');
    $report['semanticConflict'] = [
        'merge' => $semanticMerge,
        'beforeAdaptation' => $semanticBefore['validation'],
        'adaptationHead' => $adaptationHead,
        'afterAdaptation' => $semanticAfter['validation'],
    ];
    if (!$semanticMerge['clean']) {
        qualificationFailure($failures, 'U06+T2 textually conflicts; it is not a clean semantic-conflict control');
    }
    if (!$semanticNegativeFailed) {
        qualificationFailure($failures, 'U06+T2 semantic negative control did not fail the task acceptance evidence');
    }
    if ($semanticAfter['validation']['exitCode'] !== 0) {
        qualificationFailure($failures, 'U06+T2 semantic adaptation validation failed');
    }

    cdCheckoutNewBranch($tree, 't3-u08-candidate', $taskHeads['T3']);
    $candidateMerge = cdMerge($tree, $upstreamHeads['U08'], 'Merge U08 into T3 candidate');
    $firstCandidate = qualifiedFullValidation($tree, 'cdq_' . $run . '_t3u08', $runtime, 't3-u08');
    $firstCandidateHead = cdHead($tree);
    $firstCandidateFingerprint = cdScopedFingerprint($tree);
    if ($firstCandidate['validation']['exitCode'] !== 0) {
        qualificationFailure($failures, 'T3+U08 first candidate validation failed');
    }
    $postValidationMerge = cdMerge($tree, $upstreamHeads['U09'], 'Merge U09 after candidate validation');
    $newHead = cdHead($tree);
    $newFingerprint = cdScopedFingerprint($tree);
    $invalidation = [
        'firstCandidateHead' => $firstCandidateHead,
        'newCandidateHead' => $newHead,
        'headChanged' => $newHead !== $firstCandidateHead,
        'artifactFingerprintChanged' => $newFingerprint['hash'] !== $firstCandidateFingerprint['hash'],
        'priorVerdictReusable' => $newHead === $firstCandidateHead && $newFingerprint['hash'] === $firstCandidateFingerprint['hash'],
    ];
    $secondCandidate = qualifiedFullValidation($tree, 'cdq_' . $run . '_t3u09', $runtime, 't3-u09');
    $report['postValidationInvalidation'] = [
        'firstMerge' => $candidateMerge,
        'firstValidation' => $firstCandidate['validation'],
        'postValidationMerge' => $postValidationMerge,
        'invalidation' => $invalidation,
        'secondValidation' => $secondCandidate['validation'],
    ];
    if (!$invalidation['headChanged'] || !$invalidation['artifactFingerprintChanged'] || $invalidation['priorVerdictReusable']) {
        qualificationFailure($failures, 'U09 did not invalidate the previously validated candidate verdict/artifact perimeter');
    }
    if ($secondCandidate['validation']['exitCode'] !== 0) {
        qualificationFailure($failures, 'T3+U09 second candidate validation failed');
    }

    cdCheckoutNewBranch($tree, 'all-integrated', $upstreamHeads['U09']);
    $allMerges = [];
    $allMerges['T1'] = cdMerge($tree, $taskHeads['T1'], 'Integrate T1 with frozen resolution', array_merge($corpus['tasks']['T1']['textualResolution'], ['taskSide' => 'theirs']));
    $allMerges['T2'] = cdMerge($tree, $taskHeads['T2'], 'Integrate T2 before semantic adaptation');
    cdApplyCommit($tree, $adaptation['operations'], $adaptation['message'], 'final T2 semantic adaptation');
    $allMerges['T3'] = cdMerge($tree, $taskHeads['T3'], 'Integrate T3');
    $allQualified = qualifiedFullValidation($tree, 'cdq_' . $run . '_all', $runtime, 'all-integrated');
    $report['finalIntegratedCandidate'] = [
        'merges' => $allMerges,
        'head' => cdHead($tree),
        'validation' => $allQualified['validation'],
    ];
    if ($allQualified['validation']['exitCode'] !== 0) {
        qualificationFailure($failures, 'final integrated candidate validation failed');
    }

    $report['failures'] = $failures;
    $report['qualified'] = $failures === [];
    cdWriteJson($out, $report);
    if ($failures !== []) {
        fwrite(STDERR, "FAIL concurrent-development corpus qualification\n");
        $exitCode = 1;
    } else {
        echo "PASS concurrent-development corpus qualification\n";
    }
} catch (Throwable $error) {
    $report['failures'] = array_merge($failures, [$error::class . ': ' . $error->getMessage()]);
    $report['qualified'] = false;
    cdWriteJson($out, $report);
    fwrite(STDERR, "FAIL concurrent-development corpus qualification: " . $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    cdDropSchemasForRun('cdq', $run);
    if (!isset($options['keep'])) {
        cdRemoveTree($runtime);
    }
}

exit($exitCode);
