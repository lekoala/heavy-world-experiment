<?php

declare(strict_types=1);

/**
 * Focused failure-path check for Moving World cleanup.
 *
 * A syntactically broken seeding service makes ground-truth construction fail
 * after its schema has been created but before the worker can drop it. The
 * harness-level shutdown cleanup must still remove that ground-truth schema.
 */

$root = dirname(__DIR__);
$run = 'mwct' . bin2hex(random_bytes(3));
$testRoot = $root . '/runtime/moving-world-cleanup/' . $run;
$repo = $testRoot . '/repo';

/** @param list<string> $command */
function cleanupRunProcess(array $command): array
{
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start process: ' . implode(' ', $command));
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    return [
        'exitCode' => $exitCode,
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
}

function cleanupRemoveTree(string $path): void
{
    if (is_dir($path)) {
        cleanupRunProcess(['rm', '-rf', '--', $path]);
    }
}

function cleanupAdminPdo(): PDO
{
    return new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function cleanupCopy(string $source, string $destination, bool $hardlinks = false): void
{
    $result = cleanupRunProcess(['cp', $hardlinks ? '-al' : '-a', $source, $destination]);
    if ($result['exitCode'] !== 0) {
        throw new RuntimeException('Cannot copy ' . $source . ': ' . $result['stderr']);
    }
}

$failures = [];
try {
    if (!mkdir($repo . '/docs', 0777, true) && !is_dir($repo . '/docs')) {
        throw new RuntimeException('Cannot create cleanup-test workspace');
    }
    if (!mkdir($repo . '/experiments') && !is_dir($repo . '/experiments')) {
        throw new RuntimeException('Cannot create cleanup-test experiment directory');
    }
    foreach (['src', 'fixtures', 'bin', 'schema.sql', 'composer.json', 'composer.lock'] as $path) {
        cleanupCopy($root . '/' . $path, $repo . '/');
    }
    cleanupCopy($root . '/experiments/moving-world', $repo . '/experiments/');
    cleanupCopy($root . '/docs/architecture.md', $repo . '/docs/architecture.md');
    cleanupCopy($root . '/vendor', $repo . '/vendor', true);

    file_put_contents($repo . '/fixtures/WorldSeeder.php', "<?php\n\nthis is not valid PHP\n");

    $result = cleanupRunProcess([
        'php',
        $repo . '/experiments/moving-world/harness.php',
        '--profile=probe',
        '--strategies=A',
        '--sessions=1',
        '--run=' . $run,
        '--out=' . $testRoot . '/moving-world.json',
    ]);

    if ($result['exitCode'] === 0) {
        $failures[] = 'broken ground-truth construction unexpectedly succeeded';
    }
    if (!str_contains($result['stderr'] . $result['stdout'], 'Ground-truth construction failed')) {
        $failures[] = 'harness did not fail at the intended ground-truth boundary';
    }
    if (!str_contains($result['stderr'] . $result['stdout'], 'syntax error')) {
        $failures[] = 'ground-truth failure did not reach the injected seeding-service parse error';
    }
} catch (Throwable $error) {
    $failures[] = $error->getMessage();
} finally {
    $schemaCount = 0;
    try {
        $statement = cleanupAdminPdo()->prepare('SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE ?');
        $statement->execute(['mw_' . $run . '%']);
        $schemas = array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
        $schemaCount = count($schemas);
        $admin = cleanupAdminPdo();
        foreach ($schemas as $schema) {
            $admin->exec('DROP SCHEMA IF EXISTS "' . str_replace('"', '""', $schema) . '" CASCADE');
        }
    } catch (Throwable $error) {
        $failures[] = 'cleanup verification query failed: ' . $error->getMessage();
    }
    if ($schemaCount !== 0) {
        $failures[] = 'ground-truth or strategy schemas remained after harness failure: ' . $schemaCount;
    }
    if (is_dir($repo . '/runtime/moving-world/' . $run)) {
        $failures[] = 'harness runtime directory remained after failure';
    }
    cleanupRemoveTree($testRoot);
}

if ($failures !== []) {
    fwrite(STDERR, "FAIL moving-world cleanup\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "PASS moving-world cleanup\n";
