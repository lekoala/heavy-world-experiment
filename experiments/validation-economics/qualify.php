<?php

declare(strict_types=1);

/**
 * Corpus qualification — runs ONCE per corpus revision, never inline with
 * measurement. Builds the cumulative commit sequence in an isolated
 * worktree and executes BOTH full suites (phpunit, kaly) at every commit.
 * Output: qualification.json — the detection matrix the measurement phase
 * consumes. A defect whose introducing commit fails no suite is undetectable
 * and excluded from the experiment; a fix that does not restore a pass is a
 * corpus defect. Both are protocol violations, printed loudly.
 *
 * Usage: php qualify.php [--profile=small] [--output=qualification.json]
 */

require __DIR__ . '/lib.php';

$options = getopt('', ['profile::', 'output::']);
$profile = $options['profile'] ?? 'small';
$output = $options['output'] ?? __DIR__ . '/qualification.json';

$repo = dirname(__DIR__, 2);
$corpus = require __DIR__ . '/corpus.php';
$tree = sys_get_temp_dir() . '/ve-qualify-' . getmypid();

fwrite(STDERR, "Qualifying " . count($corpus) . " commits on isolated worktree (profile {$profile})\n");
veWorktreeCreate($repo, $tree);

$env = ['HEAVY_WORLD_PROFILE' => $profile, 'HEAVY_WORLD_STRATEGY' => 'c'];
foreach ($env as $key => $value) {
    putenv("{$key}={$value}");
}

$perCommit = [];
$defects = [];
$error = null;
try {
    foreach ($corpus as $commit) {
        veApplyCommit($tree, $commit);
        veGit($tree, 'add -A');
        veGit($tree, '-c user.email=ve@example.test -c user.name=ve commit -q -m ' . escapeshellarg($commit['commit'] . ': ' . $commit['intent']));

        $verdicts = [];
        foreach (['phpunit', 'kaly'] as $family) {
            $eventsFile = sys_get_temp_dir() . '/ve-qualify-events-' . $family . '-' . $commit['commit'] . ($family === 'kaly' ? '.ndjson' : '.txt');
            $command = $family === 'phpunit'
                ? ['php', 'vendor/bin/phpunit', '--log-events-verbose-text=' . $eventsFile]
                : ['php', 'vendor/bin/kaly-tests', '--bootstrap=vendor/autoload.php', '--tests=tests/Integration'];
            $outcome = veRunValidation($command, $tree, $family === 'kaly' ? $eventsFile : null);
            $classified = veClassify($outcome, $family);
            $verdicts[$family] = [
                'category' => $classified['category'],
                'testsExecuted' => $classified['testsExecuted'],
                'failedTests' => veFailedTests($eventsFile, $family),
            ];
            fwrite(STDERR, sprintf(
                "%s %-7s %s (%s tests)\n",
                $commit['commit'],
                $family,
                $classified['category'],
                $classified['testsExecuted'] ?? '?',
            ));
        }

        $perCommit[] = [
            'commit' => $commit['commit'],
            'kind' => $commit['kind'],
            'depth' => $commit['depth'],
            'intent' => $commit['intent'],
            'introduces' => $commit['introduces'] ?? null,
            'fixes' => $commit['fixes'] ?? null,
            'verdicts' => $verdicts,
        ];

        if (isset($commit['introduces'])) {
            $defects[$commit['introduces']]['introducedAt'] = $commit['commit'];
        }
        if (isset($commit['fixes'])) {
            $defects[$commit['fixes']]['fixedAt'] = $commit['commit'];
        }
    }
} catch (Throwable $failure) {
    $error = $failure->getMessage();
} finally {
    veWorktreeRemove($repo, $tree);
}

// Detection matrix with per-test failure signatures. With overlapping
// cumulative defects, "the commit fails" cannot isolate anything: the
// signature of a defect is the DIFF of failing tests between its introducing
// commit and its parent, and a fix is valid when its reverse diff removes
// exactly that signature. Interaction-free defects are a corpus design
// constraint, verified here — never assumed.
$matrix = [];
$violations = [];
$failuresByCommit = [];
foreach ($perCommit as $record) {
    $failuresByCommit[$record['commit']] = $record['verdicts'];
}
$orderedCommits = array_column($perCommit, 'commit');
foreach ($defects as $defect => $span) {
    $introducedAt = $span['introducedAt'] ?? null;
    $fixedAt = $span['fixedAt'] ?? null;
    $entry = ['introducedAt' => $introducedAt, 'fixedAt' => $fixedAt, 'suites' => []];
    foreach (['phpunit', 'kaly'] as $family) {
        $detected = false;
        $signature = [];
        $repaired = false;
        if ($introducedAt !== null) {
            $index = array_search($introducedAt, $orderedCommits, true);
            $before = $index > 0 ? ($failuresByCommit[$orderedCommits[$index - 1]][$family]['failedTests'] ?? []) : [];
            $after = $failuresByCommit[$introducedAt][$family]['failedTests'] ?? [];
            $signature = array_values(array_diff($after, $before));
            $detected = $signature !== [];
        }
        if ($fixedAt !== null) {
            $index = array_search($fixedAt, $orderedCommits, true);
            $before = $index > 0 ? ($failuresByCommit[$orderedCommits[$index - 1]][$family]['failedTests'] ?? []) : [];
            $after = $failuresByCommit[$fixedAt][$family]['failedTests'] ?? [];
            $removed = array_values(array_diff($before, $after));
            $repaired = $signature !== [] && array_diff($signature, $removed) === [];
        }
        $entry['suites'][$family] = [
            'detectedAtIntroduction' => $detected,
            'signature' => $signature,
            'repairedAtFix' => $fixedAt !== null ? $repaired : null,
        ];
        if (!$detected && $introducedAt !== null) {
            $violations[] = "defect {$defect}: no NEW failing test in {$family} at {$introducedAt} — undetectable or shadowed defects cannot measure targeting quality";
        }
        if ($fixedAt !== null && $detected && !$repaired) {
            $violations[] = "defect {$defect}: fix {$fixedAt} does not remove the introduction signature in {$family}";
        }
        if ($fixedAt === null) {
            $violations[] = "defect {$defect}: never fixed — cumulative ground truth undefined after introduction";
        }
    }
    $matrix[$defect] = $entry;
}

// Signature non-interference: if two defects share a failing test in their
// introduction signatures, attribution by intersection is ambiguous and the
// corpus cannot measure per-defect evidence. This is a corpus design
// constraint enforced here, never assumed.
$defectNames = array_keys($matrix);
foreach (['phpunit', 'kaly'] as $family) {
    for ($i = 0; $i < count($defectNames); $i++) {
        for ($j = $i + 1; $j < count($defectNames); $j++) {
            $a = $matrix[$defectNames[$i]]['suites'][$family]['signature'] ?? [];
            $b = $matrix[$defectNames[$j]]['suites'][$family]['signature'] ?? [];
            $shared = array_intersect($a, $b);
            if ($shared !== []) {
                $violations[] = "signature interference in {$family}: {$defectNames[$i]} and {$defectNames[$j]} share failing tests (" . implode(', ', array_slice($shared, 0, 2)) . ') — attribution would be ambiguous';
            }
        }
    }
}

// End-of-sequence control: every defect fixed means both suites must pass
$last = end($perCommit);
if ($last !== false) {
    foreach (['phpunit', 'kaly'] as $family) {
        if (($last['verdicts'][$family]['category'] ?? null) !== 'pass') {
            $violations[] = "end of sequence: {$family} does not pass with every defect fixed — corpus inconsistency";
        }
    }
}

$artifact = [
    'tool' => 'validation-economics qualification',
    'profile' => $profile,
    'php' => PHP_VERSION,
    'timestamp' => gmdate('c'),
    'baseCommit' => trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' rev-parse HEAD')),
    'error' => $error,
    'violations' => $violations,
    'detectionMatrix' => $matrix,
    'commits' => $perCommit,
];
file_put_contents($output, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

if ($error !== null || $violations !== []) {
    fwrite(STDERR, "QUALIFICATION FAILED\n");
    foreach ((array) $violations as $violation) {
        fwrite(STDERR, "  - {$violation}\n");
    }
    if ($error !== null) {
        fwrite(STDERR, "  - harness error: {$error}\n");
    }
    exit(1);
}
fwrite(STDERR, "Qualification valid: {$output}\n");
