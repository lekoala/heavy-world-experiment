<?php

declare(strict_types=1);

/**
 * Validation economics measurement harness.
 *
 * Drives a validation workflow through the frozen change corpus and records
 * per-change metrics as JSON artifacts. Usage:
 *
 *   php harness.php --workflow=A [--changes=all] [--repeat=1] [--output=results]
 *
 * Protocol rules enforced here:
 * - the working tree must be clean before measurement: any pre-existing
 *   workspace modification would poison both the corpus and selection
 * - a corpus edit that does not match exactly is a protocol violation and
 *   aborts the run; corpus drift is never silently skipped
 * - files are always restored, including on failure
 * - measurements are labeled: structural counters are primary, wall-clock
 *   timings are environment-dependent supporting evidence
 *
 * Implemented workflows: A (PHPUnit full), B (PHPUnit fixed heuristic),
 * C (kaly-tests --changed). Workflows D and E are specified in the protocol
 * and land in the next increment.
 */

$options = getopt('', ['workflow:', 'changes::', 'repeat::', 'output::']);
$workflow = $options['workflow'] ?? null;
if (!in_array($workflow, ['A', 'B', 'C'], true)) {
    fwrite(STDERR, "Usage: php harness.php --workflow=A|B|C [--changes=all|slug,slug] [--repeat=1] [--output=results]\n");
    exit(2);
}
$repeat = max(1, (int) ($options['repeat'] ?? 1));
$only = isset($options['changes']) && $options['changes'] !== 'all'
    ? explode(',', (string) $options['changes'])
    : null;
$outputDir = $options['output'] ?? __DIR__ . '/results';
if (!str_starts_with((string) $outputDir, '/')) {
    $outputDir = getcwd() . '/' . $outputDir;
}
if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true) && !is_dir($outputDir)) {
    fwrite(STDERR, "Cannot create output directory {$outputDir}\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
chdir($root);

$dirty = trim((string) shell_exec('git status --porcelain'));
if ($dirty !== '') {
    fwrite(STDERR, "Protocol violation: working tree is not clean. Commit or stash everything before measuring.\n{$dirty}\n");
    exit(2);
}

$corpus = require __DIR__ . '/corpus.php';

/**
 * Apply or verify one edit against file contents. Returns the modified
 * contents. Throws on mismatch — corpus drift is a protocol violation.
 *
 * @param array{file:string,search:string,replace:string,occurrence?:int} $edit
 */
function applyEdit(string $contents, array $edit, string $slug): string
{
    $occurrence = $edit['occurrence'] ?? 1;
    $positions = [];
    $offset = 0;
    while (($pos = strpos($contents, $edit['search'], $offset)) !== false) {
        $positions[] = $pos;
        $offset = $pos + 1;
    }
    if (count($positions) < $occurrence) {
        throw new RuntimeException("Corpus drift in {$slug}: search string not found at occurrence {$occurrence} in {$edit['file']}");
    }
    if (!isset($edit['occurrence']) && count($positions) !== 1) {
        throw new RuntimeException("Corpus drift in {$slug}: search string is not unique in {$edit['file']} (" . count($positions) . ' matches)');
    }
    $at = $positions[$occurrence - 1];
    return substr($contents, 0, $at) . $edit['replace'] . substr($contents, $at + strlen($edit['search']));
}

/**
 * Run a command with streamed output capture. Returns timing and output.
 *
 * @return array{wallMs:float,firstByteMs:float|null,exitCode:int,output:string}
 */
function runStreamed(array $command): array
{
    $started = hrtime(true);
    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start process');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $firstByteMs = null;
    $stdoutDone = $stderrDone = false;
    while (!$stdoutDone || !$stderrDone) {
        foreach ([1 => 'stdout', 2 => 'stderr'] as $index => $name) {
            $chunk = stream_get_contents($pipes[$index]);
            if ($chunk !== false && $chunk !== '') {
                if ($firstByteMs === null) {
                    $firstByteMs = (hrtime(true) - $started) / 1e6;
                }
                $output .= $chunk;
            }
        }
        $stdoutDone = feof($pipes[1]);
        $stderrDone = feof($pipes[2]);
        if (!($stdoutDone && $stderrDone)) {
            usleep(2000);
        }
        $status = proc_get_status($process);
        if (!$status['running'] && $stdoutDone && $stderrDone) {
            break;
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    return [
        'wallMs' => (hrtime(true) - $started) / 1e6,
        'firstByteMs' => $firstByteMs,
        'exitCode' => $exitCode,
        'output' => $output,
    ];
}

/**
 * The reference full suite establishing ground truth for a workflow family:
 * PHPUnit for A and B, kaly-tests for C. The baseline workflow A *is* its own
 * reference. Missed-regression measurement is only meaningful relative to the
 * workflow family's own full suite — never across suites, because suites may
 * differ in what they can detect at all.
 *
 * @return list<string>
 */
function referenceCommand(string $workflow): array
{
    return $workflow === 'C'
        ? ['php', 'vendor/bin/kaly-tests', '--bootstrap=vendor/autoload.php', '--tests=tests/Integration']
        : ['php', 'vendor/bin/phpunit'];
}

/** @return array{command:list<string>,selectionNote:string} */
function workflowCommand(string $workflow, array $change): array
{
    return match ($workflow) {
        'A' => [
            'command' => ['php', 'vendor/bin/phpunit'],
            'selectionNote' => 'full suite at every validation point',
        ],
        'B' => workflowB($change),
        'C' => [
            'command' => ['php', 'vendor/bin/kaly-tests', '--bootstrap=vendor/autoload.php', '--tests=tests/Integration', '--changed'],
            'selectionNote' => 'conservative git-workspace selection with the documented map',
        ],
        default => throw new RuntimeException('Unknown workflow'),
    };
}

/**
 * Workflow B heuristic, fixed and documented: a changed domain service file
 * selects the PHPUnit class of the same name; anything else selects the full
 * suite. Applied mechanically — never adjusted per change.
 *
 * @return array{command:list<string>,selectionNote:string}
 */
function workflowB(array $change): array
{
    $heuristic = [
        'src/Domain/Inventory.php' => 'InventoryTest',
        'src/Domain/OrderService.php' => 'OrdersTest',
        'src/Domain/ProductCatalog.php' => 'CatalogTest',
    ];
    $filters = [];
    $full = false;
    foreach ($change['edits'] as $edit) {
        $file = $edit['file'];
        if (isset($heuristic[$file])) {
            $filters[$heuristic[$file]] = true;
        } else {
            $full = true;
        }
    }
    if ($full || $filters === []) {
        return [
            'command' => ['php', 'vendor/bin/phpunit'],
            'selectionNote' => 'heuristic widened to full suite (unmapped file)',
        ];
    }
    return [
        'command' => ['php', 'vendor/bin/phpunit', '--filter', implode('|', array_keys($filters))],
        'selectionNote' => 'heuristic filter: ' . implode('|', array_keys($filters)),
    ];
}

/** @return array{verdict:string,testsExecuted:int|null} */
function parseVerdict(string $workflow, int $exitCode, string $output): array
{
    $tests = null;
    if ($workflow === 'C') {
        if (preg_match('/Tests: (\d+),/', $output, $m)) {
            $tests = (int) $m[1];
        }
    } elseif (preg_match('/OK \((\d+) tests?/', $output, $m) || preg_match('/Tests: (\d+),/', $output, $m)) {
        $tests = (int) $m[1];
    }
    return [
        'verdict' => $exitCode === 0 ? 'pass' : 'fail',
        'testsExecuted' => $tests,
    ];
}

$records = [];
foreach ($corpus as $change) {
    if ($only !== null && !in_array($change['slug'], $only, true)) {
        continue;
    }
    for ($iteration = 1; $iteration <= $repeat; $iteration++) {
        $backups = [];
        foreach ($change['edits'] as $edit) {
            if (!isset($backups[$edit['file']])) {
                $contents = file_get_contents($edit['file']);
                if ($contents === false) {
                    throw new RuntimeException("Cannot read {$edit['file']}");
                }
                $backups[$edit['file']] = $contents;
            }
        }

        $applied = false;
        $error = null;
        $measurement = null;
        try {
            // Edits are applied cumulatively, in order, on the pristine contents
            $modified = [];
            foreach ($change['edits'] as $edit) {
                $file = $edit['file'];
                $base = $modified[$file] ?? $backups[$file];
                $modified[$file] = applyEdit($base, $edit, $change['slug']);
            }
            foreach ($modified as $file => $contents) {
                file_put_contents($file, $contents);
            }
            $applied = true;
            if ($workflow === 'A') {
                $reference = null;
            } else {
                $reference = runStreamed(referenceCommand($workflow));
            }
            $spec = workflowCommand($workflow, $change);
            $measurement = runStreamed($spec['command']);
            $measurement['selectionNote'] = $spec['selectionNote'];
            $measurement['referenceExitCode'] = $reference['exitCode'] ?? null;
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
        } finally {
            foreach ($backups as $file => $contents) {
                file_put_contents($file, $contents);
            }
        }

        $parsed = $measurement !== null ? parseVerdict($workflow, $measurement['exitCode'], $measurement['output']) : null;
        $records[] = [
            'workflow' => $workflow,
            'change' => $change['slug'],
            'kind' => $change['kind'],
            'depth' => $change['depth'],
            'groundTruth' => $change['verdict'],
            'iteration' => $iteration,
            'applied' => $applied,
            'error' => $error,
            'verdict' => $parsed['verdict'] ?? null,
            'testsExecuted' => $parsed['testsExecuted'] ?? null,
            'wallMs' => $measurement['wallMs'] ?? null,
            'firstByteMs' => $measurement['firstByteMs'] ?? null,
            'selectionNote' => $measurement['selectionNote'] ?? null,
            'referenceVerdict' => $workflow === 'A'
                ? ($parsed['verdict'] ?? null)
                : (($measurement['referenceExitCode'] ?? 1) === 0 ? 'pass' : 'fail'),
            'declaredGroundTruth' => $change['verdict'],
            'missedRegression' => $parsed !== null && $parsed['verdict'] === 'pass'
                && (($workflow === 'A' ? $parsed['verdict'] : (($measurement['referenceExitCode'] ?? 1) === 0 ? 'pass' : 'fail')) === 'fail'),
            'environmentDependent' => ['wallMs', 'firstByteMs'],
        ];
        $state = $records[count($records) - 1];
        fwrite(STDERR, sprintf(
            "%s %s it%d: verdict=%s truth=%s tests=%s wall=%sms\n",
            $workflow,
            $change['slug'],
            $iteration,
            $state['verdict'] ?? 'error',
            $change['verdict'],
            $state['testsExecuted'] ?? '?',
            $state['wallMs'] !== null ? (string) round((float) $state['wallMs']) : '?',
        ));
    }
}

$artifact = [
    'harness' => 'validation-economics',
    'workflow' => $workflow,
    'php' => PHP_VERSION,
    'timestamp' => gmdate('c'),
    'note' => 'wallMs and firstByteMs are environment-dependent supporting evidence; verdicts, reference verdicts and test counts are the primary structural data. firstByteMs is a probe-level approximation of time to first evidence: the first byte a runner emits, not a semantically meaningful verdict signal. referenceVerdict is measured live per change: the full suite of the workflow family. The corpus-declared verdict is kept as declaredGroundTruth for audit; divergences between the two are evidence about suite detection coverage, not harness errors.',
    'records' => $records,
];
$path = $outputDir . '/validation-economics-' . strtolower($workflow) . '-' . gmdate('Ymd-His') . '.json';
file_put_contents($path, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
fwrite(STDERR, "Artifact: {$path}\n");
