<?php

declare(strict_types=1);

/**
 * Orchestrator for the probe amortization experiment (workflow D core).
 *
 * For each probe count n in {1, 2, 5, 10} and each arm, repeated:
 *
 *   independent — spawns n independent single-probe PHP processes; wall time
 *                 is the sum of child wall times plus orchestration. Each child
 *                 pays full preparation: this is the no-amortization reference.
 *
 *   phpunit     — generates a temporary PHPUnit test file with n probe methods,
 *                 runs it in one process, deletes the file. Artifact lines are
 *                 counted as test debt. Uses the same shared-world baseline
 *                 infrastructure as the permanent suite.
 *
 *   runtime     — runs the runtime arm child process (one Runtime invocation,
 *                 manual case cycling).
 *
 * Isolation verification: normal runs already assert initial state per probe.
 * A dedicated failure-injection pass per arm (failAt = middle probe) verifies
 * that a mid-probe failure with corruption does not contaminate later probes.
 *
 * Usage: php measure-amortization.php [--profile=small|standard] [--repeat=3]
 */

$options = getopt('', ['profile:', 'repeat::']);
$profile = $options['profile'] ?? 'small';
$repeat = (int) ($options['repeat'] ?? 3);
if (!in_array($profile, ['small', 'standard'], true)) {
    fwrite(STDERR, "profile must be small or standard\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$probeScript = __DIR__ . '/probe-amortization.php';
$runtimeDir = $root . '/runtime';

/** run a child process with the experiment environment, return [wallMs, exitCode, stdout] */
function veChild(array $command, string $profile): array
{
    $env = array_merge($_ENV, [
        'HEAVY_WORLD_PROFILE' => $profile,
        'HEAVY_WORLD_STRATEGY' => 'c',
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ]);
    $started = microtime(true);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $env);
    if (!is_resource($process)) {
        throw new RuntimeException('failed to spawn child');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return [(microtime(true) - $started) * 1000.0, $exit, (string) $stdout, (string) $stderr];
}

function veIndependentArm(int $n, ?int $failAt, string $profile): array
{
    $plan = veProbePlanForOrchestrator($n);
    $started = microtime(true);
    $violations = [];
    $failures = 0;
    foreach ($plan as $index => [$type, $variant]) {
        $fail = $failAt === $index ? 'fail' : 'run';
        [$wall, $exit, $stdout, $stderr] = veChild(['php', $GLOBALS['probeScript'], 'independent-probe', $type, (string) $variant, $fail], $profile);
        if ($exit !== 0 && $failAt !== $index) {
            $failures++;
            if (str_contains($stderr, 'state leaked')) {
                $violations[] = trim($stderr);
            }
        }
    }
    return [
        'wallMs' => (microtime(true) - $started) * 1000.0,
        'worldBuilds' => $n,
        'violations' => $violations,
        'unexpectedFailures' => $failures,
        'artifactLines' => 0,
    ];
}

function vePhpunitArm(int $n, ?int $failAt, string $profile, string $root, string $runtimeDir): array
{
    // Generate the probe test file — a validation artifact with a line cost.
    $methods = [];
    $plan = veProbePlanForOrchestrator($n);
    foreach ($plan as $index => [$type, $variant]) {
        $fail = $failAt === $index ? 'true' : 'false';
        $methods[] = <<<PHP
            public function testProbe{$index}(): void
            {
                if ({$fail}) {
                    \$this->case->db->execute('INSERT INTO orders (reference, customer_id, status, total_minor, created_at) VALUES (?, ?, ?, ?, NOW())', ['CORRUPT', 1, 'pending', 0]);
                    self::fail('injected probe failure after corruption');
                }
                \\veProbes()['{$type}'](\$this->case, {$variant});
                self::assertTrue(true);
            }
            PHP;
    }
    $body = implode("\n\n", $methods);
    $testFile = $runtimeDir . '/ProbeTest.php';
    if (!is_dir($runtimeDir)) {
        mkdir($runtimeDir, 0777, true);
    }
    $source = <<<PHP
    <?php

    declare(strict_types=1);

    namespace HeavyWorld\\Probe;

    use HeavyWorld\\Baseline\\Support\\HeavyWorldTestCase;

    require_once dirname(__DIR__) . '/experiments/validation-economics/probe-amortization.php';

    final class ProbeTest extends HeavyWorldTestCase
    {
    {$body}
    }

    PHP;
    // the probe library must be loadable without executing its CLI entry — use a guard constant
    $source = str_replace(
        "require_once dirname(__DIR__) . '/experiments/validation-economics/probe-amortization.php';",
        "if (!defined('VE_PROBE_LIB')) { define('VE_PROBE_LIB', true); }\nrequire_once dirname(__DIR__) . '/experiments/validation-economics/probe-amortization.php';",
        $source,
    );
    file_put_contents($testFile, $source);
    $artifactLines = substr_count($source, "\n") + 1;

    [$wall, $exit, $stdout, $stderr] = veChild(
        ['php', 'vendor/bin/phpunit', '-c', 'phpunit.xml.dist', $testFile],
        $profile,
    );
    // isolation violations surface as test failures mentioning 'state leaked'
    $violations = [];
    if (str_contains($stdout . $stderr, 'state leaked')) {
        $violations[] = 'isolation violation detected in phpunit arm output';
    }
    unlink($testFile);

    return [
        'wallMs' => $wall,
        'worldBuilds' => 1,
        'violations' => $violations,
        'unexpectedFailures' => $failAt === null && $exit !== 0 ? 1 : 0,
        'artifactLines' => $artifactLines,
        'exitCode' => $exit,
    ];
}

function veRuntimeArmRun(int $n, ?int $failAt, string $profile): array
{
    [$wall, $exit, $stdout, $stderr] = veChild(
        array_values(array_filter(['php', $GLOBALS['probeScript'], 'runtime-arm', (string) $n, $failAt === null ? null : (string) $failAt], static fn ($v) => $v !== null)),
        $profile,
    );
    $decoded = json_decode(trim($stdout), true);
    if (!is_array($decoded)) {
        return ['wallMs' => $wall, 'worldBuilds' => null, 'violations' => [], 'unexpectedFailures' => 1, 'artifactLines' => 0, 'error' => 'runtime arm did not produce JSON: ' . substr($stderr, 0, 300)];
    }
    $decoded['artifactLines'] = 0;
    $decoded['unexpectedFailures'] = 0;
    $decoded['processWallMs'] = $wall;
    return $decoded;
}

/** @return list<array{0: string, 1: int}> probe plan without loading the library into this process */
function veProbePlanForOrchestrator(int $n): array
{
    $types = ['stock-available', 'place-order', 'price-determinism', 'cancel-order', 'catalog-distribution'];
    $plan = [];
    for ($i = 0; $i < $n; $i++) {
        $plan[] = [$types[$i % count($types)], intdiv($i, count($types))];
    }
    return $plan;
}

$GLOBALS['probeScript'] = $probeScript;

$results = [];
foreach ([1, 2, 5, 10] as $n) {
    foreach (['independent', 'phpunit', 'runtime'] as $arm) {
        $runs = [];
        for ($r = 0; $r < $repeat; $r++) {
            echo "n={$n} arm={$arm} repeat={$r}\n";
            $runs[] = match ($arm) {
                'independent' => veIndependentArm($n, null, $profile),
                'phpunit' => vePhpunitArm($n, null, $profile, $root, $runtimeDir),
                'runtime' => veRuntimeArmRun($n, null, $profile),
            };
        }
        // failure-injection pass: corrupt + fail the middle probe, verify isolation holds after failure
        $failAt = $n >= 2 ? 1 : 0;
        echo "n={$n} arm={$arm} failure-injection\n";
        $injected = match ($arm) {
            'independent' => veIndependentArm($n, $failAt, $profile),
            'phpunit' => vePhpunitArm($n, $failAt, $profile, $root, $runtimeDir),
            'runtime' => veRuntimeArmRun($n, $failAt, $profile),
        };
        $results["n{$n}"][$arm] = ['runs' => $runs, 'failureInjection' => $injected];
    }
}

$artifact = [
    'experiment' => 'probe-amortization',
    'profile' => $profile,
    'repeat' => $repeat,
    'probeCounts' => [1, 2, 5, 10],
    'generatedAt' => date('c'),
    'note' => 'Constant code revision per arm. Runtime open/close costs are inside wall times. '
        . 'artifactLines is the test-debt proxy: probe code that must exist as a validation artifact. '
        . 'Independent-arm world builds equal the probe count by construction.',
    'results' => $results,
];

$outDir = __DIR__ . '/results';
if (!is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}
$path = $outDir . '/amortization-' . $profile . '-' . date('Ymd-His') . '.json';
file_put_contents($path, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo "artifact: {$path}\n";
