<?php

declare(strict_types=1);

/**
 * Moving World measurement harness (P1/P2).
 *
 * Drives revision-bound, broad-fingerprint, scoped-fingerprint and negative
 * control artifact lifetime policies through the frozen corpus. Application
 * revisions are applied to a disposable workspace copy; every construction,
 * restoration and ground-truth measurement runs in a fresh PHP process.
 *
 * Usage:
 *   php experiments/moving-world/harness.php --profile=probe --out=benchmarks/results/moving-world.json
 */

$options = getopt('', ['profile::', 'out::', 'strategies::', 'sessions::', 'run::']);
$profile = (string) ($options['profile'] ?? 'probe');
if (!in_array($profile, ['probe', 'small', 'standard', 'heavy'], true)) {
    fwrite(STDERR, "Unknown profile {$profile}\n");
    exit(2);
}
$out = (string) ($options['out'] ?? 'benchmarks/results/moving-world.json');
$strategyNames = array_map('trim', explode(',', (string) ($options['strategies'] ?? 'A,B,C,D,Dx,E')));
$validStrategies = ['A', 'B', 'C', 'D', 'Dx', 'E'];
foreach ($strategyNames as $strategy) {
    if (!in_array($strategy, $validStrategies, true)) {
        fwrite(STDERR, "Unknown strategy {$strategy}; expected one of " . implode(',', $validStrategies) . "\n");
        exit(2);
    }
}
$sessionsPerRevision = max(1, (int) ($options['sessions'] ?? 2));
$run = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($options['run'] ?? ('mw' . bin2hex(random_bytes(4))))));
if (!is_string($run) || $run === '') {
    fwrite(STDERR, "Invalid run id\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$corpus = require __DIR__ . '/corpus.php';
$runtimeRoot = $root . '/runtime/moving-world/' . $run;
$workspace = $runtimeRoot . '/workspace';
if (!str_starts_with($out, '/')) {
    $out = $root . '/' . $out;
}

/** @param list<string> $command */
function runProcess(array $command): array
{
    $started = microtime(true);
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
        'wallMs' => (microtime(true) - $started) * 1000,
    ];
}

function cpuTimeMicros(): int
{
    $usage = getrusage();
    return ((int) $usage['ru_utime.tv_sec'] + (int) $usage['ru_stime.tv_sec']) * 1_000_000
        + (int) $usage['ru_utime.tv_usec']
        + (int) $usage['ru_stime.tv_usec'];
}

function adminPdo(): PDO
{
    return new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function normalizeAbsolutePath(string $path): string
{
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return '/' . implode('/', $parts);
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $result = runProcess(['rm', '-rf', '--', $path]);
    if ($result['exitCode'] !== 0) {
        throw new RuntimeException('Cannot remove disposable tree ' . $path . ': ' . $result['stderr']);
    }
}

function prepareWorkspace(string $root, string $workspace): void
{
    removeTree(dirname($workspace));
    if (!mkdir($workspace . '/docs', 0777, true) && !is_dir($workspace . '/docs')) {
        throw new RuntimeException('Cannot create revision workspace');
    }
    foreach (['src', 'fixtures', 'bin', 'schema.sql', 'composer.json', 'composer.lock'] as $path) {
        $result = runProcess(['cp', '-a', $root . '/' . $path, $workspace . '/']);
        if ($result['exitCode'] !== 0) {
            throw new RuntimeException('Cannot copy ' . $path . ': ' . $result['stderr']);
        }
    }
    $result = runProcess(['cp', '-a', $root . '/docs/architecture.md', $workspace . '/docs/architecture.md']);
    if ($result['exitCode'] !== 0) {
        throw new RuntimeException('Cannot copy architecture documentation: ' . $result['stderr']);
    }
    // vendor is immutable input for this corpus. Hardlink-copy it, never symlink
    // it: Composer must still resolve application sources inside the workspace.
    $result = runProcess(['cp', '-al', $root . '/vendor', $workspace . '/vendor']);
    if ($result['exitCode'] !== 0) {
        throw new RuntimeException('Cannot hardlink-copy vendor: ' . $result['stderr']);
    }
}

/** @param array{file:string,search:string,replace:string,occurrence?:int} $edit */
function applyEdit(string $workspace, array $edit, string $revision): void
{
    $path = $workspace . '/' . $edit['file'];
    if (!is_file($path)) {
        throw new RuntimeException("Corpus drift in {$revision}: missing {$edit['file']}");
    }
    $contents = (string) file_get_contents($path);
    $occurrence = $edit['occurrence'] ?? 1;
    $positions = [];
    $offset = 0;
    while (($position = strpos($contents, $edit['search'], $offset)) !== false) {
        $positions[] = $position;
        $offset = $position + 1;
    }
    if (count($positions) < $occurrence) {
        throw new RuntimeException("Corpus drift in {$revision}: search string not found in {$edit['file']}");
    }
    if (!isset($edit['occurrence']) && count($positions) !== 1) {
        throw new RuntimeException("Corpus drift in {$revision}: search string is not unique in {$edit['file']}");
    }
    $at = $positions[$occurrence - 1];
    $updated = substr($contents, 0, $at) . $edit['replace'] . substr($contents, $at + strlen($edit['search']));
    file_put_contents($path, $updated);
}

/** @param list<string> $paths @return array{hash:string,files:int,bytes:int} */
function fingerprintPaths(string $workspace, array $paths): array
{
    $files = [];
    foreach ($paths as $path) {
        $absolute = $workspace . '/' . $path;
        if (is_file($absolute)) {
            $files[] = $path;
            continue;
        }
        if (!is_dir($absolute)) {
            throw new RuntimeException('Fingerprint input is missing: ' . $path);
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $full = $file->getPathname();
            $relative = substr($full, strlen($workspace) + 1);
            $files[] = str_replace('\\', '/', $relative);
        }
    }
    sort($files);
    $hash = hash_init('sha256');
    $bytes = 0;
    foreach ($files as $relative) {
        $contents = (string) file_get_contents($workspace . '/' . $relative);
        $bytes += strlen($contents);
        hash_update($hash, $relative . "\0" . strlen($contents) . "\0" . $contents . "\0");
    }
    return ['hash' => hash_final($hash), 'files' => count($files), 'bytes' => $bytes];
}

/** @return array{hash:string,files:int,bytes:int} */
function strategyFingerprint(string $strategy, string $workspace): array
{
    if ($strategy === 'C') {
        return fingerprintPaths($workspace, [
            'src',
            'fixtures',
            'bin',
            'schema.sql',
            'composer.json',
            'composer.lock',
        ]);
    }
    $scoped = [
        'schema.sql',
        'composer.json',
        'composer.lock',
        'fixtures/WorldProfile.php',
        'fixtures/WorldSeeder.php',
        'src/Domain/ProductCatalog.php',
        'src/Domain/CustomerRegistry.php',
        'src/Domain/Inventory.php',
        'src/Domain/OrderService.php',
        'src/Domain/TransactionBoundary.php',
        'src/Infra/NestedTransactionBoundary.php',
    ];
    if ($strategy === 'Dx') {
        $scoped = array_values(array_filter($scoped, static fn (string $path): bool => $path !== 'src/Domain/Inventory.php'));
    }
    return fingerprintPaths($workspace, $scoped);
}

function schemaName(string $run, string $strategy): string
{
    return 'mw_' . $run . '_' . strtolower($strategy);
}

function groundSchemaName(string $run, int $revisionIndex): string
{
    return 'mw_' . $run . '_g' . $revisionIndex;
}

/** @return array<string,mixed> */
function runWorker(string $root, string $workspace, string $action, string $schema, string $profile, string $canonical, string $resultFile): array
{
    $command = [
        'php',
        $root . '/experiments/moving-world/worker.php',
        '--action=' . $action,
        '--tree=' . $workspace,
        '--schema=' . $schema,
        '--profile=' . $profile,
        '--canonical=' . $canonical,
        '--out=' . $resultFile,
    ];
    $process = runProcess($command);
    $result = null;
    if (is_file($resultFile)) {
        $decoded = json_decode((string) file_get_contents($resultFile), true);
        if (is_array($decoded)) {
            $result = $decoded;
        }
    }
    if ($result === null) {
        $result = [
            'ok' => false,
            'error' => 'worker did not produce a result artifact',
            'stderr' => $process['stderr'],
            'stdout' => $process['stdout'],
        ];
    }
    $result['processExitCode'] = $process['exitCode'];
    $result['processWallMs'] = round($process['wallMs'], 3);
    return $result;
}

/** @return array<string,string|null> */
function dependencyRevisions(string $root): array
{
    $lock = json_decode((string) file_get_contents($root . '/composer.lock'), true);
    $wanted = ['lekoala/kaly-db' => null, 'lekoala/kaly-tests' => null, 'carthage-software/mago' => null];
    foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
        $name = $package['name'] ?? null;
        if (is_string($name) && array_key_exists($name, $wanted)) {
            $wanted[$name] = (string) ($package['version'] ?? 'unknown');
        }
    }
    return $wanted;
}

function postgresVersion(): string
{
    return (string) adminPdo()->query('SHOW server_version')->fetchColumn();
}

$normalizedOut = normalizeAbsolutePath($out);
if ($normalizedOut === $runtimeRoot || str_starts_with($normalizedOut, $runtimeRoot . '/')) {
    fwrite(STDERR, "The output artifact cannot live inside the disposable run directory\n");
    exit(2);
}

$schemas = [];
$groundSchemas = [];
register_shutdown_function(static function () use (&$schemas, &$groundSchemas, $runtimeRoot): void {
    $admin = adminPdo();
    foreach (array_merge(array_values($schemas), $groundSchemas) as $schema) {
        $admin->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
    }
    removeTree($runtimeRoot);
});

prepareWorkspace($root, $workspace);

$states = [];
$admin = adminPdo();
foreach ($strategyNames as $strategy) {
    $schemas[$strategy] = schemaName($run, $strategy);
    $states[$strategy] = [
        'hasArtifact' => false,
        'artifactRevision' => null,
        'artifactFingerprint' => null,
        'referenceCanonical' => null,
    ];
    $admin->exec('DROP SCHEMA IF EXISTS ' . $schemas[$strategy] . ' CASCADE');
}

$cells = [];
$groundTruth = [];
$startedAt = microtime(true);

foreach ($corpus as $revisionIndex => $revision) {
    foreach ($revision['edits'] as $edit) {
        applyEdit($workspace, $edit, (string) $revision['revision']);
    }

    $revisionId = (string) $revision['revision'];
    $groundCanonicalPath = $runtimeRoot . '/canonical/ground-' . $revisionId . '.json';
    $groundResultPath = $runtimeRoot . '/results/ground-' . $revisionId . '.json';
    $groundSchema = groundSchemaName($run, $revisionIndex);
    $groundSchemas[] = $groundSchema;
    $ground = runWorker(
        $root,
        $workspace,
        'ground',
        $groundSchema,
        $profile,
        $groundCanonicalPath,
        $groundResultPath,
    );
    if (($ground['ok'] ?? false) !== true) {
        throw new RuntimeException('Ground-truth construction failed at ' . $revisionId . ': ' . ($ground['error'] ?? 'unknown error'));
    }
    $truthCanonical = (string) file_get_contents($groundCanonicalPath);
    $groundTruth[] = [
        'revision' => $revisionId,
        'class' => $revision['class'],
        'expectation' => $revision['expectation'],
        'expectedCanonicalChange' => $revision['expectedCanonicalChange'],
        'canonicalSha256' => $ground['canonical']['sha256'],
        'canonicalBytes' => $ground['canonical']['bytes'],
        'rowCounts' => $ground['canonical']['rowCounts'],
        'constructionMs' => $ground['constructionMs'],
        'seedSqlCount' => $ground['seedSqlCount'],
        'snapshotSqlCount' => $ground['snapshotSqlCount'],
        'costBoundary' => 'outside the measured workflows',
    ];

    for ($session = 1; $session <= $sessionsPerRevision; $session++) {
        $rotation = ($revisionIndex + $session) % count($strategyNames);
        $orderedStrategies = array_merge(array_slice($strategyNames, $rotation), array_slice($strategyNames, 0, $rotation));
        foreach ($orderedStrategies as $strategy) {
            $state = $states[$strategy];
            $checkStart = microtime(true);
            $checkCpuStart = cpuTimeMicros();
            $fingerprint = null;
            if (in_array($strategy, ['C', 'D', 'Dx'], true)) {
                $fingerprint = strategyFingerprint($strategy, $workspace);
            }
            $validityCheckMs = (microtime(true) - $checkStart) * 1000;
            $validityCheckCpuMs = (cpuTimeMicros() - $checkCpuStart) / 1000;

            $decision = null;
            $reason = null;
            if (!$state['hasArtifact']) {
                $decision = 'construct';
                $reason = 'initial artifact construction';
            } elseif ($strategy === 'A') {
                $decision = 'construct';
                $reason = 'ephemeral session policy';
            } elseif ($strategy === 'E') {
                $decision = 'restore';
                $reason = 'unconditional reuse negative control';
            } elseif ($strategy === 'B') {
                $decision = $state['artifactRevision'] === $revisionId ? 'restore' : 'construct';
                $reason = $decision === 'restore' ? 'identical revision' : 'repository revision changed';
            } else {
                $decision = $state['artifactFingerprint'] === $fingerprint['hash'] ? 'restore' : 'construct';
                $reason = $decision === 'restore' ? 'fingerprint unchanged' : 'fingerprint changed';
            }

            $canonicalPath = $runtimeRoot . '/canonical/' . strtolower($strategy) . '-' . $revisionId . '-s' . $session . '.json';
            $resultPath = $runtimeRoot . '/results/' . strtolower($strategy) . '-' . $revisionId . '-s' . $session . '.json';
            $worker = runWorker(
                $root,
                $workspace,
                $decision === 'construct' ? 'build' : 'restore',
                $schemas[$strategy],
                $profile,
                $canonicalPath,
                $resultPath,
            );
            $workerOk = ($worker['ok'] ?? false) === true;
            $preparedCanonical = $workerOk && is_file($canonicalPath) ? (string) file_get_contents($canonicalPath) : null;
            $canonicalEqual = $preparedCanonical !== null && hash_equals($truthCanonical, $preparedCanonical);
            $reused = $decision === 'restore';
            $hadArtifact = $state['hasArtifact'];
            $priorReferenceCanonical = $state['referenceCanonical'];

            if ($decision === 'construct' && $workerOk) {
                $state = [
                    'hasArtifact' => true,
                    'artifactRevision' => $revisionId,
                    'artifactFingerprint' => $fingerprint['hash'] ?? null,
                    'referenceCanonical' => $preparedCanonical,
                ];
            }
            $states[$strategy] = $state;

            $invalidationClass = 'not-applicable';
            if ($decision === 'construct' && $hadArtifact) {
                $invalidationClass = hash_equals($truthCanonical, (string) $priorReferenceCanonical)
                    ? 'unnecessary'
                    : 'necessary';
            } elseif ($decision === 'construct') {
                $invalidationClass = 'initial';
            }

            $cell = [
                'revision' => $revisionId,
                'revisionClass' => $revision['class'],
                'session' => $session,
                'strategy' => $strategy,
                'decision' => $decision,
                'reason' => $reason,
                'workerOk' => $workerOk,
                'error' => $worker['error'] ?? null,
                'canonicalEqual' => $canonicalEqual,
                'validCacheHit' => $reused && $canonicalEqual,
                'undetectedStaleArtifact' => $reused && !$canonicalEqual,
                'invalidationClass' => $invalidationClass,
                'validityCheckMs' => round($validityCheckMs, 3),
                'validityCheckCpuMs' => round($validityCheckCpuMs, 3),
                'filesInspected' => $fingerprint['files'] ?? 0,
                'bytesInspected' => $fingerprint['bytes'] ?? 0,
                'fingerprintSha256' => $fingerprint['hash'] ?? null,
                'constructionMs' => $worker['constructionMs'] ?? 0.0,
                'constructionCpuMs' => $worker['constructionCpuMs'] ?? 0.0,
                'restorationMs' => $worker['restorationMs'] ?? 0.0,
                'restorationCpuMs' => $worker['restorationCpuMs'] ?? 0.0,
                'validationMs' => $worker['validationMs'] ?? 0.0,
                'validationCpuMs' => $worker['validationCpuMs'] ?? 0.0,
                'validationAttempted' => $worker['validationAttempted'] ?? false,
                'seedSqlCount' => $worker['seedSqlCount'] ?? 0,
                'snapshotSqlCount' => $worker['snapshotSqlCount'] ?? 0,
                'restorationSqlCount' => $worker['restorationSqlCount'] ?? 0,
                'validationSqlCount' => $worker['validationSqlCount'] ?? 0,
                'transactionSqlCount' => $worker['transactionSqlCount'] ?? 0,
                'canonicalSha256' => $worker['canonical']['sha256'] ?? null,
                'processWallMs' => $worker['processWallMs'] ?? null,
            ];
            $cell['measuredWorkflowMs'] = round(
                $cell['validityCheckMs'] + $cell['constructionMs'] + $cell['restorationMs'] + $cell['validationMs'],
                3,
            );
            $cell['measuredWorkflowCpuMs'] = round(
                $cell['validityCheckCpuMs'] + $cell['constructionCpuMs'] + $cell['restorationCpuMs'] + $cell['validationCpuMs'],
                3,
            );
            $cells[] = $cell;
        }
    }
}

$summaries = [];
foreach ($strategyNames as $strategy) {
    $own = array_values(array_filter($cells, static fn (array $cell): bool => $cell['strategy'] === $strategy));
    $summaries[$strategy] = [
        'sessions' => count($own),
        'artifactConstructions' => count(array_filter($own, static fn (array $cell): bool => $cell['decision'] === 'construct')),
        'artifactRestorations' => count(array_filter($own, static fn (array $cell): bool => $cell['decision'] === 'restore')),
        'validCacheHits' => count(array_filter($own, static fn (array $cell): bool => $cell['validCacheHit'])),
        'necessaryInvalidations' => count(array_filter($own, static fn (array $cell): bool => $cell['invalidationClass'] === 'necessary')),
        'unnecessaryInvalidations' => count(array_filter($own, static fn (array $cell): bool => $cell['invalidationClass'] === 'unnecessary')),
        'undetectedStaleArtifacts' => count(array_filter($own, static fn (array $cell): bool => $cell['undetectedStaleArtifact'])),
        'filesInspected' => array_sum(array_column($own, 'filesInspected')),
        'bytesInspected' => array_sum(array_column($own, 'bytesInspected')),
        'validationExecutions' => count(array_filter($own, static fn (array $cell): bool => ($cell['validationAttempted'] ?? false) === true)),
        'workerFailures' => count(array_filter($own, static fn (array $cell): bool => !$cell['workerOk'])),
        'validityCheckingMs' => round(array_sum(array_column($own, 'validityCheckMs')), 3),
        'validityCheckingCpuMs' => round(array_sum(array_column($own, 'validityCheckCpuMs')), 3),
        'constructionMs' => round(array_sum(array_column($own, 'constructionMs')), 3),
        'constructionCpuMs' => round(array_sum(array_column($own, 'constructionCpuMs')), 3),
        'restorationMs' => round(array_sum(array_column($own, 'restorationMs')), 3),
        'restorationCpuMs' => round(array_sum(array_column($own, 'restorationCpuMs')), 3),
        'validationMs' => round(array_sum(array_column($own, 'validationMs')), 3),
        'validationCpuMs' => round(array_sum(array_column($own, 'validationCpuMs')), 3),
        'cumulativeWorkflowMs' => round(array_sum(array_column($own, 'measuredWorkflowMs')), 3),
        'cumulativeWorkflowCpuMs' => round(array_sum(array_column($own, 'measuredWorkflowCpuMs')), 3),
        'seedSqlCount' => array_sum(array_column($own, 'seedSqlCount')),
        'snapshotSqlCount' => array_sum(array_column($own, 'snapshotSqlCount')),
        'restorationSqlCount' => array_sum(array_column($own, 'restorationSqlCount')),
        'validationSqlCount' => array_sum(array_column($own, 'validationSqlCount')),
        'transactionSqlCount' => array_sum(array_column($own, 'transactionSqlCount')),
    ];
}

$artifact = [
    'experiment' => 'moving-world',
    'phase' => 'P1/P2 reference-world validity and invalidation strategies',
    'protocolVersion' => 'moving-world-1',
    'run' => $run,
    'profile' => $profile,
    'sessionsPerRevision' => $sessionsPerRevision,
    'meta' => [
        'php' => PHP_VERSION,
        'postgresql' => postgresVersion(),
        'dependencies' => dependencyRevisions($root),
        'corpusSha256' => hash('sha256', (string) json_encode($corpus, JSON_UNESCAPED_SLASHES)),
        'generatedAt' => gmdate(DATE_ATOM),
        'timingBoundary' => 'structural counts are primary; timings are environment-dependent',
        'groundTruthBoundary' => 'each revision ground truth is a fresh service-built world outside the measured workflows',
        'cpuBoundary' => 'CPU metrics are PHP user+system time; database work is represented structurally by SQL counters',
    ],
    'strategies' => [
        'A' => 'ephemeral: reconstruct the reference artifact on every development session',
        'B' => 'revision-bound: reuse only within an identical synthetic repository revision',
        'C' => 'broad fingerprint: hash src, fixtures, bin, schema.sql and composer manifests',
        'D' => 'scoped fingerprint: hash explicitly declared construction inputs and dependency boundaries',
        'Dx' => 'negative variant of D: the Inventory implementation input is deliberately omitted',
        'E' => 'unconditional reuse: never invalidate after initial construction; intentional negative control',
    ],
    'groundTruth' => $groundTruth,
    'summaries' => $summaries,
    'cells' => $cells,
    'harnessWallMs' => round((microtime(true) - $startedAt) * 1000, 3),
];

$directory = dirname($out);
if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
    throw new RuntimeException('Cannot create artifact directory');
}
file_put_contents($out, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'moving-world artifact: ' . $out . "\n";
foreach ($summaries as $strategy => $summary) {
    echo sprintf(
        "%s constructions=%d restorations=%d valid-hits=%d unnecessary=%d stale=%d workflow=%.1fms\n",
        $strategy,
        $summary['artifactConstructions'],
        $summary['artifactRestorations'],
        $summary['validCacheHits'],
        $summary['unnecessaryInvalidations'],
        $summary['undetectedStaleArtifacts'],
        $summary['cumulativeWorkflowMs'],
    );
}
