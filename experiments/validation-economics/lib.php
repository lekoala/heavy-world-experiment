<?php

declare(strict_types=1);

/**
 * Shared engine for the validation economics qualification and measurement
 * tools. Nothing here makes judgments: classification helpers only label
 * outcomes, and callers decide what is evidence.
 */

final class VeException extends RuntimeException
{
}

/**
 * Apply one exact-string edit. Throws VeException on drift — a corpus edit
 * that does not match exactly is a protocol violation, never skipped.
 *
 * @param array{file:string,search:string,replace:string,occurrence?:int} $edit
 */
function veApplyEdit(string $contents, array $edit, string $context): string
{
    $positions = [];
    $offset = 0;
    while (($pos = strpos($contents, $edit['search'], $offset)) !== false) {
        $positions[] = $pos;
        $offset = $pos + 1;
    }
    $occurrence = $edit['occurrence'] ?? null;
    if ($occurrence === null && count($positions) !== 1) {
        throw new VeException("corpus drift in {$context}: search string matches " . count($positions) . " times in {$edit['file']}, expected exactly 1");
    }
    if ($occurrence !== null && count($positions) < $occurrence) {
        throw new VeException("corpus drift in {$context}: occurrence {$occurrence} not found in {$edit['file']} (" . count($positions) . ' matches)');
    }
    $at = $positions[($occurrence ?? 1) - 1];
    return substr($contents, 0, $at) . $edit['replace'] . substr($contents, $at + strlen($edit['search']));
}

/**
 * Apply a commit's edits cumulatively inside a directory. Edits within one
 * commit apply in order to the evolving file contents.
 *
 * @param array{edits:list<array{file:string,search:string,replace:string,occurrence?:int}>} $commit
 */
function veApplyCommit(string $tree, array $commit): void
{
    $modified = [];
    foreach ($commit['edits'] as $edit) {
        $path = $tree . '/' . $edit['file'];
        if (!array_key_exists($file = $edit['file'], $modified)) {
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new VeException("cannot read {$path}");
            }
            $modified[$file] = $contents;
        }
        $modified[$file] = veApplyEdit($modified[$file], $edit, $commit['commit'] ?? 'unknown');
    }
    foreach ($modified as $file => $contents) {
        if (file_put_contents($tree . '/' . $file, $contents) === false) {
            throw new VeException("cannot write {$tree}/{$file}");
        }
    }
}

/**
 * Create an isolated worktree of the repository at the current HEAD, with a
 * vendor symlink so the committed tooling resolves. The worktree shares the
 * PostgreSQL service (schemas are run-isolated) but no git state.
 */
function veWorktreeCreate(string $repo, string $path): void
{
    veWorktreeRemove($repo, $path);
    $cmd = 'git -C ' . escapeshellarg($repo) . ' worktree add --detach ' . escapeshellarg($path) . ' HEAD 2>&1';
    exec($cmd, $out, $code);
    if ($code !== 0) {
        throw new VeException('worktree creation failed: ' . implode("\n", $out));
    }
    // vendor is hardlink-copied, not symlinked: composer autoload paths are
    // relative to the vendor directory, so a symlink would resolve HeavyWorld\
    // sources into the main repository and the mutations would never be tested.
    // Hardlinks are read-shared but the corpus never edits vendor.
    exec('cp -al ' . escapeshellarg($repo . '/vendor') . ' ' . escapeshellarg($path . '/vendor') . ' 2>&1', $copyOut, $copyCode);
    if ($copyCode !== 0) {
        exec('cp -r ' . escapeshellarg($repo . '/vendor') . ' ' . escapeshellarg($path . '/vendor') . ' 2>&1', $copyOut, $copyCode);
    }
    if ($copyCode !== 0) {
        throw new VeException('cannot copy vendor into the worktree: ' . implode("\n", $copyOut));
    }
}

function veWorktreeRemove(string $repo, string $path): void
{
    if (is_dir($path)) {
        exec('git -C ' . escapeshellarg($repo) . ' worktree remove --force ' . escapeshellarg($path) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            // fall back to manual cleanup; a stale worktree must not block measurement
            exec('rm -rf ' . escapeshellarg($path));
            exec('git -C ' . escapeshellarg($repo) . ' worktree prune 2>&1');
        }
    }
}

function veGit(string $tree, string $command): string
{
    exec('git -C ' . escapeshellarg($tree) . ' ' . $command . ' 2>&1', $out, $code);
    if ($code !== 0) {
        throw new VeException("git {$command} failed in {$tree}: " . implode("\n", $out));
    }
    return implode("\n", $out);
}

/**
 * Outcome classification — the three error families the protocol requires
 * to keep distinct. Infrastructure and harness errors are not test
 * failures and must never be counted as regression evidence.
 *
 * @return array{category:string,exitCode:int,output:string,wallMs:float,eventsPath:string|null}
 */
function veRunValidation(array $command, string $cwd, ?string $eventsAbsolutePath = null): array
{
    if ($eventsAbsolutePath !== null) {
        // Event logs live OUTSIDE the worktree: kaly's output path guard
        // refuses to write over git-tracked paths, and committing event logs
        // into the corpus sequence would corrupt exactly that invariant.
        if (file_exists($eventsAbsolutePath)) {
            unlink($eventsAbsolutePath);
        }
        // both runners accept their event-log option appended at the end
        $isKaly = str_contains(implode(' ', $command), 'kaly-tests');
        $command[] = $isKaly ? '--events=' . $eventsAbsolutePath : '--log-events-text=' . $eventsAbsolutePath;
    }

    $started = hrtime(true);
    $process = proc_open(
        implode(' ', array_map('escapeshellarg', $command)),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
    );
    if (!is_resource($process)) {
        return [
            'category' => 'infrastructure-error',
            'exitCode' => -1,
            'output' => 'proc_open failed',
            'wallMs' => 0.0,
            'eventsPath' => null,
        ];
    }
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $wallMs = (hrtime(true) - $started) / 1e6;
    $combined = (string) $output . (string) $stderr;

    if ($exitCode === 0) {
        $category = 'pass';
    } elseif ($exitCode === 1 || $exitCode === 2) {
        // Both runners use non-zero exits for test failures; runner usage
        // errors are indistinguishable by code alone, so the harness treats
        // missing parseable summaries as harness errors below.
        $category = 'test-failure';
    } else {
        $category = 'infrastructure-error';
    }

    return [
        'category' => $category,
        'exitCode' => $exitCode,
        'output' => $combined,
        'wallMs' => $wallMs,
        'eventsPath' => $eventsAbsolutePath !== null && file_exists($eventsAbsolutePath) ? $eventsAbsolutePath : null,
    ];
}

/**
 * Promote a raw validation outcome to a classified verdict. A failure exit
 * without any parseable test summary is a harness error, not a test
 * failure — this is the line the protocol draws between the three families.
 *
 * @return array{category:string,testsExecuted:int|null}
 */
function veClassify(array $outcome, string $family): array
{
    $tests = null;
    if ($family === 'kaly') {
        if (preg_match('/Tests: (\d+), passed: (\d+), failed: (\d+)/', $outcome['output'], $m)) {
            $tests = (int) $m[1];
        }
    } elseif (preg_match('/OK \((\d+) tests?/', $outcome['output'], $m) || preg_match('/Tests:\s*(\d+)[,.]/', $outcome['output'], $m)) {
        $tests = (int) $m[1];
    }
    $category = $outcome['category'];
    if ($category === 'test-failure' && $tests === null) {
        $category = 'harness-error';
    }
    return ['category' => $category, 'testsExecuted' => $tests];
}

/**
 * Extract the set of failed test identifiers from a runner's structured
 * event log. phpunit verbose text events and kaly NDJSON events are both
 * machine-readable; nothing here parses human output.
 *
 * @return list<string>
 */
function veFailedTests(string $eventsFile, string $family): array
{
    if (!is_file($eventsFile)) {
        return [];
    }
    $failed = [];
    foreach ((array) file($eventsFile, FILE_IGNORE_NEW_LINES) as $line) {
        if ($family === 'kaly') {
            $event = json_decode($line, true);
            if (is_array($event) && ($event['event'] ?? null) === 'case:result' && in_array($event['status'] ?? null, ['failed', 'error'], true)) {
                $failed[] = (string) $event['id'];
            }
        } elseif (preg_match('/Test (?:Failed|Errored) \(([^)]+)\)/', $line, $m)) {
            $failed[] = $m[1];
        }
    }
    return $failed;
}
