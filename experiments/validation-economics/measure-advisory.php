<?php

declare(strict_types=1);

/**
 * Workflow E advisory measurement — does static structural information
 * (callgraph impact + mago analysis) correctly explain and prioritize
 * validation, and at what cost?
 *
 * Reviewer constraint implemented by construction: the advisory is measured
 * as EXPLANATION AND PRIORITIZATION evidence, never as selection. The output
 * never claims exhaustiveness; misses are the measurement, not a failure of
 * the experiment.
 *
 * Per defect-introducing commit of the qualified corpus, on the dirty
 * pre-commit tree (the developer's actual workspace state):
 *
 * - callgraph `impact` on the uncommitted changes: which test files/symbols
 *   does it flag as affected? Compared against the qualified failure
 *   signature of the defect (ground truth):
 *     hit       — impact flags at least one signature test (explains the validation)
 *     partial   — impact flags tests but none of the signature
 *     silent    — impact flags nothing at all
 * - index cost: cold build vs warm reuse, wall time
 * - mago analyze on changed files: diagnostics count and wall time
 *
 * Expected structural limit, measured rather than asserted: heavy-world
 * services couple through SQL, not method calls. A mutation whose evidence
 * travels through the database (fixture seeding, transaction boundaries)
 * has no call-graph edge to the failing test — the advisory must be silent
 * there, and that silence is the documented reason selection may never be
 * advisory-only.
 *
 * Usage: php measure-advisory.php [--profile=small]
 */

require __DIR__ . '/lib.php';

$options = getopt('', ['profile::']);
$profile = $options['profile'] ?? 'small';
$repo = dirname(__DIR__, 2);

$qualification = json_decode((string) file_get_contents(__DIR__ . '/qualification.json'), true);
if (!is_array($qualification) || ($qualification['violations'] ?? ['x']) !== []) {
    fwrite(STDERR, "qualification absent or invalid — run qualify.php first\n");
    exit(2);
}
if (($qualification['profile'] ?? null) !== $profile) {
    fwrite(STDERR, "qualification profile mismatch — re-run qualify.php --profile={$profile}\n");
    exit(2);
}
$matrix = $qualification['detectionMatrix'];

$corpus = require __DIR__ . '/corpus.php';
$cg = '/home/ubuntu/.claude/skills/callgraph/callgraph.sh';

/** run a command in the worktree, return [wallMs, stdout] */
function veExec(array $command, string $cwd): array
{
    $started = microtime(true);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        throw new RuntimeException('spawn failed');
    }
    $stdout = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return [(microtime(true) - $started) * 1000.0, (string) $stdout];
}

/** map a qualified test signature to the file impact would flag */
function veSignatureFiles(array $signature): array
{
    $files = [];
    foreach ($signature as $test) {
        // phpunit: HeavyWorld\Baseline\InventoryTest::testX → tests/Baseline/InventoryTest.php
        // kaly: tests/Integration/orders.test.php::test name → itself
        if (str_starts_with($test, 'tests/')) {
            $files[explode('::', $test)[0]] = true;
        } elseif (str_starts_with($test, 'HeavyWorld\\Baseline\\')) {
            $class = explode('::', $test)[0];
            $files['tests/Baseline/' . substr($class, strlen('HeavyWorld\\Baseline\\')) . '.php'] = true;
        }
    }
    return array_keys($files);
}

$tree = sys_get_temp_dir() . '/ve-advisory-' . bin2hex(random_bytes(4));
$results = [];

try {
    veWorktreeCreate($repo, $tree);
    foreach ($corpus as $commit) {
        veApplyCommit($tree, $commit);
        if (!isset($commit['introduces'])) {
            veGit($tree, 'add -A');
            veGit($tree, '-c user.email=ve@example.test -c user.name=ve commit -q -m ' . escapeshellarg($commit['commit']));
            continue;
        }
        $defect = $commit['introduces'];
        echo "== {$commit['commit']} {$defect}\n";

        // cold index: delete any callgraph cache then build through impact
        foreach (glob($tree . '/.callgraph*') ?: [] as $cache) {
            is_dir($cache) ? null : unlink($cache);
        }
        [$coldMs, $coldOut] = veExec(['bash', $cg, '--project', $tree, 'impact'], $tree);
        // warm index: second run reuses it
        [$warmMs, $warmOut] = veExec(['bash', $cg, '--project', $tree, 'impact'], $tree);
        // depth sensitivity: transitive impact at depth 3 — the fan-out itself
        // is the widening signal for infrastructure mutations
        [, $deepOut] = veExec(['bash', $cg, '--project', $tree, 'impact', '--depth', '3'], $tree);

        // which test files does impact flag?
        $flagged = [];
        // impact lists multiple tests on ONE line separated by middots —
        // preg_match_all is required, preg_match would silently keep the first
        foreach (explode("\n", $warmOut) as $line) {
            if (preg_match_all('#(tests/\S+?\.php)#', $line, $m)) {
                foreach ($m[1] as $file) {
                    $flagged[$file] = true;
                }
            }
        }
        $flagged = array_keys($flagged);

        // compare against ground truth: union of both suites' signatures
        $signatureFiles = [];
        foreach (['phpunit', 'kaly'] as $family) {
            foreach (veSignatureFiles($matrix[$defect]['suites'][$family]['signature'] ?? []) as $f) {
                $signatureFiles[$f] = true;
            }
        }
        $signatureFiles = array_keys($signatureFiles);
        $hits = array_intersect($flagged, $signatureFiles);

        $verdict = $flagged === [] ? 'silent'
            : ($hits !== [] ? 'hit' : 'partial');

        // same analysis at depth 3, plus the fan-out cost: how many test files
        // would the deep advisory run — correctness through widening has a price
        $deepFlagged = [];
        foreach (explode("\n", $deepOut) as $line) {
            if (preg_match_all('#(tests/\S+?\.php)#', $line, $m)) {
                foreach ($m[1] as $file) {
                    $deepFlagged[$file] = true;
                }
            }
        }
        $deepFlagged = array_keys($deepFlagged);
        $deepHits = array_intersect($deepFlagged, $signatureFiles);
        $deepVerdict = $deepFlagged === [] ? 'silent'
            : ($deepHits !== [] ? 'hit' : 'partial');

        // mago on the changed files
        $changedFiles = array_column($commit['edits'], 'file');
        [$magoMs, $magoOut] = veExec(
            array_merge(['php', 'vendor/bin/mago', 'analyze'], $changedFiles),
            $tree,
        );
        $magoDiagnostics = preg_match_all('/error\[|warning\[|help\[/', $magoOut);

        $results[$defect] = [
            'commit' => $commit['commit'],
            'changedFiles' => $changedFiles,
            'impactVerdict' => $verdict,
            'impactFlaggedTests' => $flagged,
            'signatureTestFiles' => $signatureFiles,
            'signatureHits' => array_values($hits),
            'deepImpactVerdict' => $deepVerdict,
            'deepFlaggedCount' => count($deepFlagged),
            'deepSignatureHits' => array_values($deepHits),
            'indexColdMs' => round($coldMs, 1),
            'indexWarmMs' => round($warmMs, 1),
            'magoMs' => round($magoMs, 1),
            'magoDiagnostics' => $magoDiagnostics,
        ];
        echo "   {$verdict} — cold {$results[$defect]['indexColdMs']}ms warm {$results[$defect]['indexWarmMs']}ms mago {$results[$defect]['magoMs']}ms\n";

        veGit($tree, 'add -A');
        veGit($tree, '-c user.email=ve@example.test -c user.name=ve commit -q -m ' . escapeshellarg($commit['commit']));
    }
} finally {
    veWorktreeRemove($repo, $tree);
}

$artifact = [
    'experiment' => 'workflow-e-advisory',
    'profile' => $profile,
    'generatedAt' => date('c'),
    'note' => 'Advisory measured as explanation/prioritization evidence, never as selection. '
        . 'hit = impact flags at least one signature test file; silent = nothing flagged. '
        . 'Silence on SQL-coupled defects is the structural limit that forbids advisory-only selection.',
    'defects' => $results,
];
$path = __DIR__ . '/results/advisory-' . $profile . '-' . date('Ymd-His') . '.json';
file_put_contents($path, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo "artifact: {$path}\n";
