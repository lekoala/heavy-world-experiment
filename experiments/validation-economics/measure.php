<?php

declare(strict_types=1);

/**
 * Validation economics measurement — drives one workflow through the
 * qualified cumulative corpus in an isolated worktree.
 *
 * Protocol:
 * - editing-loop checkpoint: after applying each commit's edits, BEFORE the
 *   git commit — the tree is dirty, exactly like a developer's workspace.
 *   The workflow's editing validation runs here.
 * - integration checkpoint: end of the sequence — the full suite of the
 *   workflow's family. The full suite remains the integration proof in
 *   every workflow, including the selective ones.
 * - the corpus is deterministic: mutations and fixes are pre-scripted. What
 *   is measured is observational — had the developer validated with this
 *   workflow, at which checkpoint would evidence of each defect first
 *   appear, and at what cost. Nothing here simulates a developer reacting.
 * - measurement NEVER runs the reference full suite inline: ground truth
 *   comes exclusively from qualification.json, produced once per corpus
 *   revision.
 *
 * Metrics per validation run, from structured events only:
 * - TTFV: time to first identifiable test verdict
 * - TTFA: time to first evidence authorizing a decision under the fixed
 *   policy: first FAILING verdict if any (authorizes "stop and fix"),
 *   otherwise completion of the validation scope (authorizes "proceed")
 * - TTFF: time to the final verdict of the validation run
 * - wall: total process time (includes runner startup overhead the event
 *   clocks do not see)
 * - tests executed, preparation counters from the shared-world metrics
 *   artifacts
 *
 * Usage: php measure.php --workflow=A|B|C [--repeat=1] [--profile=small]
 */

require __DIR__ . '/lib.php';

$options = getopt('', ['workflow:', 'repeat::', 'profile::', 'output::']);
$workflow = $options['workflow'] ?? null;
if (!in_array($workflow, ['A', 'Bsafe', 'Bfocus', 'C'], true)) {
    fwrite(STDERR, "Usage: php measure.php --workflow=A|Bsafe|Bfocus|C [--repeat=1] [--profile=small]\n");
    exit(2);
}
$repeat = max(1, (int) ($options['repeat'] ?? 1));
$profile = $options['profile'] ?? 'small';

$repo = dirname(__DIR__, 2);
$qualificationPath = __DIR__ . '/qualification.json';
if (!is_file($qualificationPath)) {
    fwrite(STDERR, "qualification.json missing — run qualify.php first. Measurement never establishes ground truth inline.\n");
    exit(2);
}
$qualification = json_decode((string) file_get_contents($qualificationPath), true);
if (!is_array($qualification) || ($qualification['violations'] ?? ['x']) !== []) {
    fwrite(STDERR, "qualification is absent or invalid — refusing to measure against unknown ground truth\n");
    exit(2);
}
// Profile adequacy: the detection matrix is only valid for the profile it
// was qualified on. A suite may detect different behaviors at different
// world scales; reusing a matrix across profiles without re-qualification
// is a protocol violation. (A future evidence step may verify that the
// matrix is profile-invariant for this corpus; until then, exact match.)
if (($qualification['profile'] ?? null) !== $profile) {
    fwrite(STDERR, "qualification profile (" . ($qualification['profile'] ?? '?') . ") does not match measurement profile ({$profile}) — re-run qualify.php --profile={$profile}\n");
    exit(2);
}
// Corpus revision adequacy: the qualification must belong to the current
// repository revision, otherwise the detection matrix may describe a
// different application.
$head = trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' rev-parse HEAD'));
if (($qualification['baseCommit'] ?? null) !== $head) {
    fwrite(STDERR, "qualification base commit differs from HEAD — re-run qualify.php after corpus or application changes\n");
    exit(2);
}

$corpus = require __DIR__ . '/corpus.php';
putenv('HEAVY_WORLD_PROFILE=' . $profile);
putenv('HEAVY_WORLD_STRATEGY=c');

/**
 * The editing-loop validation command for a workflow. The tree is dirty at
 * this point; workflow C's --changed reads the workspace exactly as a
 * developer's runner would.
 *
 * @return array{command:list<string>,family:string,note:string}
 */
function veEditingCommand(string $workflow, array $commit): array
{
    return match ($workflow) {
        'A' => [
            'command' => ['php', 'vendor/bin/phpunit'],
            'family' => 'phpunit',
            'note' => 'full suite at every editing checkpoint',
        ],
        'Bsafe' => veHeuristicCommand($commit, true),
        'Bfocus' => veHeuristicCommand($commit, false),
        'C' => [
            'command' => ['php', 'vendor/bin/kaly-tests', '--bootstrap=vendor/autoload.php', '--tests=tests/Integration', '--changed'],
            'family' => 'kaly',
            'note' => 'conservative workspace selection with the documented map',
        ],
    };
}

/**
 * Workflow B fixed heuristic, unchanged since P1: a changed domain service
 * file selects the same-named PHPUnit class, anything else widens to full.
 *
 * @return array{command:list<string>,family:string,note:string}
 */
function veHeuristicCommand(array $commit, bool $widens): array
{
    // Frozen policies, fixed before corpus v3 measurement and never adjusted:
    // - Bsafe widens to the full suite on any unmapped file (careful developer)
    // - Bfocus never widens: unmapped files produce no validation at all
    //   (speed-first developer); the empty selection is measured as exactly
    //   that — zero cost, zero evidence — never silently upgraded.
    $heuristic = [
        'src/Domain/Inventory.php' => 'InventoryTest',
        'src/Domain/OrderService.php' => 'OrdersTest',
        'src/Domain/ProductCatalog.php' => 'CatalogTest',
    ];
    $filters = [];
    $unmapped = false;
    foreach ($commit['edits'] as $edit) {
        if (isset($heuristic[$edit['file']])) {
            $filters[$heuristic[$edit['file']]] = true;
        } else {
            $unmapped = true;
        }
    }
    if ($widens && ($unmapped || $filters === [])) {
        return [
            'command' => ['php', 'vendor/bin/phpunit'],
            'family' => 'phpunit',
            'note' => 'Bsafe widened to full (unmapped file)',
        ];
    }
    if ($filters === []) {
        return [
            'command' => [],
            'family' => 'phpunit',
            'note' => 'Bfocus selected nothing (no mapped file) — zero-cost zero-evidence validation',
        ];
    }
    return [
        'command' => ['php', 'vendor/bin/phpunit', '--filter', implode('|', array_keys($filters))],
        'family' => 'phpunit',
        'note' => 'heuristic filter: ' . implode('|', array_keys($filters)),
    ];
}

function veIntegrationCommand(string $workflow): array
{
    return $workflow === 'C'
        ? [['php', 'vendor/bin/kaly-tests', '--bootstrap=vendor/autoload.php', '--tests=tests/Integration'], 'kaly']
        : [['php', 'vendor/bin/phpunit'], 'phpunit'];
}

/**
 * Temporal metrics from structured events. Returns null timestamps when the
 * events are absent or unparseable — missing metrics are published as
 * missing, never interpolated.
 *
 * @return array{ttfvMs:float|null,ttfaMs:float|null,ttffMs:float|null,firstFailureMs:float|null}
 */
function veTemporalMetrics(string $eventsFile, string $family): array
{
    $firstVerdict = null;
    $firstFailure = null;
    $final = null;
    if (!is_file($eventsFile)) {
        return ['ttfvMs' => null, 'ttfaMs' => null, 'ttffMs' => null, 'firstFailureMs' => null];
    }
    foreach ((array) file($eventsFile, FILE_IGNORE_NEW_LINES) as $line) {
        if ($family === 'kaly') {
            $event = json_decode($line, true);
            if (!is_array($event)) {
                continue;
            }
            $elapsed = isset($event['elapsedMs']) ? (float) $event['elapsedMs'] : null;
            if (($event['event'] ?? null) === 'case:result' && $elapsed !== null) {
                $firstVerdict ??= $elapsed;
                if (in_array($event['status'] ?? null, ['failed', 'error'], true)) {
                    $firstFailure ??= $elapsed;
                }
            }
            if (($event['event'] ?? null) === 'run:finish' && $elapsed !== null) {
                $final = $elapsed;
            }
        } else {
            // phpunit verbose events: [HH:MM:SS.nnnnnnnnn / duration] [bytes] Message
            if (!preg_match('/^\[(\d+):(\d+):(\d+\.\d+) \/[^\]]+\] \[\d+ bytes\] (.+)$/', $line, $m)) {
                continue;
            }
            $elapsed = ((int) $m[1] * 3600 + (int) $m[2] * 60 + (float) $m[3]) * 1000.0;
            $message = $m[4];
            if (str_starts_with($message, 'Test Passed') || str_starts_with($message, 'Test Failed') || str_starts_with($message, 'Test Errored')) {
                $firstVerdict ??= $elapsed;
                if (!str_starts_with($message, 'Test Passed')) {
                    $firstFailure ??= $elapsed;
                }
            }
            if (str_starts_with($message, 'Test Runner Finished')) {
                $final = $elapsed;
            }
        }
    }
    // TTFA policy: first failing verdict authorizes "stop and fix";
    // otherwise completion of the validation scope authorizes "proceed".
    $ttfa = $firstFailure ?? $final;
    return [
        'ttfvMs' => $firstVerdict,
        'ttfaMs' => $ttfa,
        'ttffMs' => $final,
        'firstFailureMs' => $firstFailure,
    ];
}

/** @return array{worldBuilds:int,statements:int}|null */
function vePreparationCounters(string $tree, array $beforeArtifacts): ?array
{
    $dir = $tree . '/benchmarks/results/raw';
    $found = [];
    if (is_dir($dir)) {
        foreach ((array) glob($dir . '/heavy-world-*.json') as $file) {
            if (!in_array($file, $beforeArtifacts, true)) {
                $found[] = $file;
            }
        }
    }
    if ($found === []) {
        return null;
    }
    $builds = 0;
    $statements = 0;
    foreach ($found as $file) {
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data)) {
            $builds += (int) ($data['worldBuildCount'] ?? 0);
            foreach ((array) ($data['phases'] ?? []) as $phase) {
                $statements += (int) ($phase['statements'] ?? 0);
            }
        }
    }
    return ['worldBuilds' => $builds, 'statements' => $statements, 'artifacts' => count($found)];
}

function veSnapshotArtifacts(string $tree): array
{
    $dir = $tree . '/benchmarks/results/raw';
    return is_dir($dir) ? (array) glob($dir . '/heavy-world-*.json') : [];
}

$allRuns = [];
for ($iteration = 1; $iteration <= $repeat; $iteration++) {
    $tree = sys_get_temp_dir() . '/ve-measure-' . getmypid() . '-' . $iteration;
    veWorktreeCreate($repo, $tree);
    fwrite(STDERR, "iteration {$iteration}: measuring workflow {$workflow}\n");
    try {
        foreach ($corpus as $commit) {
            veApplyCommit($tree, $commit);

            // editing-loop checkpoint: the tree is dirty, as in a real workspace
            $spec = veEditingCommand($workflow, $commit);
            $eventsFile = sys_get_temp_dir() . '/ve-measure-events-' . $workflow . '-' . $commit['commit'] . '-' . $iteration . ($spec['family'] === 'kaly' ? '.ndjson' : '.txt');
            $command = $spec['command'];
            if ($spec['family'] === 'phpunit') {
                $command[] = '--log-events-verbose-text=' . $eventsFile;
            }
            if ($spec['command'] === []) {
                // frozen Bfocus policy: nothing selected means nothing runs
                $outcome = ['category' => 'no-validation', 'exitCode' => 0, 'output' => '', 'wallMs' => 0.0, 'eventsPath' => null];
                $classified = ['category' => 'no-validation', 'testsExecuted' => 0];
                $temporal = ['ttfvMs' => null, 'ttfaMs' => null, 'ttffMs' => null, 'firstFailureMs' => null];
                $preparation = null;
                $failedTests = [];
            } else {
                $before = veSnapshotArtifacts($tree);
                $outcome = veRunValidation($command, $tree, $spec['family'] === 'kaly' ? $eventsFile : null);
                $classified = veClassify($outcome, $spec['family']);
                $temporal = veTemporalMetrics($eventsFile, $spec['family']);
                $preparation = vePreparationCounters($tree, $before);
                $failedTests = veFailedTests($eventsFile, $spec['family']);
            }

            $allRuns[] = [
                'iteration' => $iteration,
                'checkpoint' => 'editing',
                'commit' => $commit['commit'],
                'kind' => $commit['kind'],
                'introduces' => $commit['introduces'] ?? null,
                'fixes' => $commit['fixes'] ?? null,
                'family' => $spec['family'],
                'note' => $spec['note'],
                'category' => $classified['category'],
                'testsExecuted' => $classified['testsExecuted'],
                'wallMs' => $outcome['wallMs'],
                'ttfvMs' => $temporal['ttfvMs'],
                'ttfaMs' => $temporal['ttfaMs'],
                'ttffMs' => $temporal['ttffMs'],
                'firstFailureMs' => $temporal['firstFailureMs'],
                'failedTests' => $failedTests,
                'preparation' => $preparation,
            ];
            fwrite(STDERR, sprintf(
                "  %s %-12s cat=%s tests=%s wall=%.0f ttfv=%s ttff=%s\n",
                $commit['commit'],
                $commit['kind'],
                $classified['category'],
                $classified['testsExecuted'] ?? '?',
                $outcome['wallMs'],
                $temporal['ttfvMs'] !== null ? (string) round($temporal['ttfvMs']) : '-',
                $temporal['ttffMs'] !== null ? (string) round($temporal['ttffMs']) : '-',
            ));

            veGit($tree, 'add -A');
            veGit($tree, '-c user.email=ve@example.test -c user.name=ve commit -q -m ' . escapeshellarg($commit['commit']));
        }

        // integration checkpoint: the full suite, always
        [$command, $family] = veIntegrationCommand($workflow);
        $eventsFile = sys_get_temp_dir() . '/ve-measure-events-' . $workflow . '-integration-' . $iteration . ($family === 'kaly' ? '.ndjson' : '.txt');
        if ($family === 'phpunit') {
            $command[] = '--log-events-verbose-text=' . $eventsFile;
        }
        $before = veSnapshotArtifacts($tree);
        $outcome = veRunValidation($command, $tree, $family === 'kaly' ? $eventsFile : null);
        $classified = veClassify($outcome, $family);
        $temporal = veTemporalMetrics($eventsFile, $family);
        $allRuns[] = [
            'iteration' => $iteration,
            'checkpoint' => 'integration',
            'commit' => 'end',
            'kind' => 'integration',
            'introduces' => null,
            'fixes' => null,
            'family' => $family,
            'note' => 'full suite integration proof',
            'category' => $classified['category'],
            'testsExecuted' => $classified['testsExecuted'],
            'wallMs' => $outcome['wallMs'],
            'ttfvMs' => $temporal['ttfvMs'],
            'ttfaMs' => $temporal['ttfaMs'],
            'ttffMs' => $temporal['ttffMs'],
            'firstFailureMs' => $temporal['firstFailureMs'],
            'preparation' => vePreparationCounters($tree, $before),
        ];
        fwrite(STDERR, "  integration: cat={$classified['category']} tests=" . ($classified['testsExecuted'] ?? '?') . "\n");
    } catch (Throwable $failure) {
        fwrite(STDERR, "harness error in iteration {$iteration}: {$failure->getMessage()}\n");
        $allRuns[] = ['iteration' => $iteration, 'checkpoint' => 'harness', 'category' => 'harness-error', 'error' => $failure->getMessage()];
    } finally {
        veWorktreeRemove($repo, $tree);
    }
}

$artifact = [
    'tool' => 'validation-economics measurement',
    'workflow' => $workflow,
    'profile' => $profile,
    'repeat' => $repeat,
    'php' => PHP_VERSION,
    'timestamp' => gmdate('c'),
    'baseCommit' => trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' rev-parse HEAD')),
    'qualificationBase' => $qualification['baseCommit'] ?? null,
    'comparability' => 'TTFV/TTFF use runner-native event clocks: phpunit timestamps start at process bootstrap, kaly elapsedMs at run start. Runner startup overhead differs and is visible in wallMs instead. Per-test verdict timestamps are comparable as within-run relative evidence, not as absolute cross-runner measurements.',
    'environmentDependent' => ['wallMs', 'ttfvMs', 'ttfaMs', 'ttffMs'],
    'detectionMatrix' => $qualification['detectionMatrix'],
    'runs' => $allRuns,
];
$out = ($options['output'] ?? null) ?: __DIR__ . '/results/measure-' . strtolower($workflow) . '-' . $profile . '-' . gmdate('Ymd-His') . '.json';
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
fwrite(STDERR, "Artifact: {$out}\n");
