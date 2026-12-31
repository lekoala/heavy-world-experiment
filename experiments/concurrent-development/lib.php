<?php

declare(strict_types=1);

/** Experiment-local Git, validation and artifact helpers for P4a. */

final class CdException extends RuntimeException
{
}

function cdChildCpuMs(): float
{
    if (!function_exists('getrusage')) {
        throw new CdException('child-process CPU measurement requires getrusage or /usr/bin/time');
    }
    $usage = getrusage(1);
    if (!is_array($usage)) {
        throw new CdException('child-process CPU measurement is unavailable');
    }
    $userSeconds = (float) ($usage['ru_utime.tv_sec'] ?? 0) + ((float) ($usage['ru_utime.tv_usec'] ?? 0) / 1000000);
    $systemSeconds = (float) ($usage['ru_stime.tv_sec'] ?? 0) + ((float) ($usage['ru_stime.tv_usec'] ?? 0) / 1000000);
    return ($userSeconds + $systemSeconds) * 1000;
}

/** @param list<string> $command @return array{exitCode:int,stdout:string,stderr:string,wallMs:float,cpuMs:float} */
function cdRun(array $command, string $cwd, array $env = [], bool $measureCpu = false): array
{
    $started = microtime(true);
    $pipes = [];
    $inheritedEnv = getenv();
    $processEnv = array_merge(is_array($inheritedEnv) ? $inheritedEnv : [], $env);
    $cpuFile = null;
    $childCpuStartMs = null;
    $timedCommand = $command;
    if ($measureCpu) {
        if (is_file('/usr/bin/time')) {
            $cpuFile = tempnam(sys_get_temp_dir(), 'cd-cpu-');
            if ($cpuFile === false) {
                throw new CdException('cannot allocate child-process CPU measurement output');
            }
            $timedCommand = array_merge(['/usr/bin/time', '-f', '%U %S', '-o', $cpuFile], $command);
        } else {
            $childCpuStartMs = cdChildCpuMs();
        }
    }
    $process = proc_open($timedCommand, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $processEnv);
    if (!is_resource($process)) {
        throw new CdException('Cannot start process: ' . implode(' ', $command));
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $cpuMs = 0.0;
    if ($measureCpu && is_string($cpuFile)) {
        $cpuOutput = is_file($cpuFile) ? trim((string) file_get_contents($cpuFile)) : '';
        if (is_file($cpuFile)) {
            unlink($cpuFile);
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $cpuOutput))));
        $measurement = $lines === [] ? '' : (string) end($lines);
        $parts = preg_split('/\s+/', $measurement);
        if (!is_array($parts) || count($parts) < 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            throw new CdException('child-process CPU measurement is missing or malformed');
        }
        $cpuMs = ((float) $parts[0] + (float) $parts[1]) * 1000;
    } elseif ($measureCpu && $childCpuStartMs !== null) {
        $cpuMs = cdChildCpuMs() - $childCpuStartMs;
    }
    return [
        'exitCode' => $exitCode,
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
        'wallMs' => (microtime(true) - $started) * 1000,
        'cpuMs' => max(0.0, $cpuMs),
    ];
}

/** @param list<string> $args */
function cdGit(string $tree, array $args, bool $allowFailure = false): array
{
    $result = cdRun(array_merge(['git'], $args), $tree);
    if (!$allowFailure && $result['exitCode'] !== 0) {
        throw new CdException('git ' . implode(' ', $args) . ' failed: ' . $result['stderr']);
    }
    return $result;
}

function cdRemoveTree(string $path): void
{
    if (is_dir($path)) {
        cdRun(['rm', '-rf', '--', $path], dirname($path));
    }
}

function cdCopyVendor(string $sourceRoot, string $tree): void
{
    if (is_dir($tree . '/vendor')) {
        return;
    }
    $copy = cdRun(['cp', '-al', $sourceRoot . '/vendor', $tree . '/vendor'], $sourceRoot);
    if ($copy['exitCode'] !== 0) {
        $copy = cdRun(['cp', '-a', $sourceRoot . '/vendor', $tree . '/vendor'], $sourceRoot);
    }
    if ($copy['exitCode'] !== 0) {
        throw new CdException('Cannot copy vendor into validation tree: ' . $copy['stderr']);
    }
}

function cdCloneFixture(string $sourceRoot, string $path, string $baseRef): void
{
    cdRemoveTree($path);
    $clone = cdRun(['git', 'clone', '--quiet', '--no-hardlinks', $sourceRoot, $path], $sourceRoot);
    if ($clone['exitCode'] !== 0) {
        throw new CdException('Cannot clone fixture repository: ' . $clone['stderr']);
    }
    cdGit($path, ['checkout', '--quiet', '--detach', $baseRef]);
    cdGit($path, ['config', 'user.name', 'Heavy World P4 Probe']);
    cdGit($path, ['config', 'user.email', 'heavy-world-p4@example.invalid']);
    cdCopyVendor($sourceRoot, $path);
}

function cdApplyOperations(string $tree, array $operations, string $context): void
{
    foreach ($operations as $index => $operation) {
        $file = $operation['file'] ?? null;
        if (!is_string($file) || str_contains($file, '..')) {
            throw new CdException("Invalid corpus file in {$context} operation {$index}");
        }
        $path = $tree . '/' . $file;
        if (($operation['op'] ?? null) === 'create') {
            if (file_exists($path)) {
                throw new CdException("Corpus drift in {$context}: file already exists: {$file}");
            }
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0777, true)) {
                throw new CdException("Cannot create directory for {$file}");
            }
            file_put_contents($path, (string) $operation['content']);
            continue;
        }
        if (($operation['op'] ?? null) !== 'replace') {
            throw new CdException("Unknown corpus operation in {$context}");
        }
        if (!is_file($path)) {
            throw new CdException("Corpus drift in {$context}: missing file {$file}");
        }
        $contents = (string) file_get_contents($path);
        $search = (string) $operation['search'];
        $replace = (string) $operation['replace'];
        if (($operation['occurrence'] ?? null) === 'all') {
            $count = 0;
            $updated = str_replace($search, $replace, $contents, $count);
            if ($count === 0) {
                throw new CdException("Corpus drift in {$context}: search string not found in {$file}");
            }
            file_put_contents($path, $updated);
            continue;
        }
        $position = (($operation['position'] ?? null) === 'last') ? strrpos($contents, $search) : strpos($contents, $search);
        if ($position === false) {
            throw new CdException("Corpus drift in {$context}: search string not found in {$file}");
        }
        if (!isset($operation['position']) && substr_count($contents, $search) !== 1) {
            throw new CdException("Corpus drift in {$context}: search string is not unique in {$file}");
        }
        file_put_contents($path, substr($contents, 0, $position) . $replace . substr($contents, $position + strlen($search)));
    }
}

function cdApplyCommit(string $tree, array $operations, string $message, string $context): string
{
    cdApplyOperations($tree, $operations, $context);
    cdGit($tree, ['add', '-A']);
    $diff = cdGit($tree, ['diff', '--cached', '--quiet'], true);
    if ($diff['exitCode'] === 0) {
        throw new CdException("Corpus operation produced no commit in {$context}");
    }
    cdGit($tree, ['commit', '--quiet', '-m', $message]);
    return trim(cdGit($tree, ['rev-parse', 'HEAD'])['stdout']);
}

function cdHead(string $tree): string
{
    return trim(cdGit($tree, ['rev-parse', 'HEAD'])['stdout']);
}

/** @return array{hash:string,files:int,bytes:int} */
function cdFingerprintPaths(string $workspace, array $paths): array
{
    $files = [];
    foreach ($paths as $path) {
        $absolute = $workspace . '/' . $path;
        if (is_file($absolute)) {
            $files[] = $path;
            continue;
        }
        if (!is_dir($absolute)) {
            throw new CdException('Fingerprint input is missing: ' . $path);
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($workspace) + 1));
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

/** Correct Moving World scoped construction-input fingerprint. */
function cdScopedFingerprint(string $workspace): array
{
    return cdFingerprintPaths($workspace, [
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
    ]);
}

function cdAdminPdo(): PDO
{
    return new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function cdDropSchemasLike(string $pattern): int
{
    $admin = cdAdminPdo();
    $statement = $admin->prepare('SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE ?');
    $statement->execute([$pattern]);
    $schemas = $statement->fetchAll(PDO::FETCH_COLUMN);
    foreach ($schemas as $schema) {
        $admin->exec('DROP SCHEMA IF EXISTS "' . str_replace('"', '""', (string) $schema) . '" CASCADE');
    }
    return count($schemas);
}

/** Drop only schemas carrying this exact run prefix plus the harness separator. */
function cdDropSchemasForRun(string $prefix, string $run): int
{
    $escaped = strtr($prefix . '_' . $run, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    return cdDropSchemasLike($escaped . '\\_%');
}

/** @return array{schema:string,wallMs:float,result:array<string,mixed>} */
function cdBuildArtifact(string $tree, string $schema, string $runtime, string $profile = 'small'): array
{
    if (!is_dir($runtime) && !mkdir($runtime, 0777, true)) {
        throw new CdException('Cannot create artifact runtime');
    }
    $result = cdRun([
        'php',
        $tree . '/experiments/moving-world/worker.php',
        '--action=build',
        '--tree=' . $tree,
        '--schema=' . $schema,
        '--profile=' . $profile,
        '--canonical=' . $runtime . '/' . $schema . '-canonical.json',
        '--out=' . $runtime . '/' . $schema . '-worker.json',
    ], $tree);
    if ($result['exitCode'] !== 0) {
        throw new CdException('artifact construction failed for ' . $schema . ': ' . $result['stderr']);
    }
    $worker = json_decode((string) file_get_contents($runtime . '/' . $schema . '-worker.json'), true);
    return ['schema' => $schema, 'wallMs' => $result['wallMs'], 'result' => is_array($worker) ? $worker : []];
}

/** @return array{exitCode:int,wallMs:float,cpuMs:float,selectedFiles:int,plannedTests:int,fullRun:bool,emptyReason:?string,output:string,report:array<string,mixed>} */
function cdPlan(string $tree, string $changedRef, string $jsonPath): array
{
    $result = cdRun([
        'php',
        'vendor/bin/kaly-tests',
        'plan',
        '--bootstrap=vendor/autoload.php',
        '--tests=tests/Integration',
        '--changed=' . $changedRef,
        '--json=' . $jsonPath,
    ], $tree, [], true);
    $report = [];
    if (is_file($jsonPath)) {
        $decoded = json_decode((string) file_get_contents($jsonPath), true);
        if (is_array($decoded)) {
            $report = $decoded;
        }
    }
    $selection = is_array($report['selection'] ?? null) ? $report['selection'] : [];
    $tests = is_array($report['tests'] ?? null) ? $report['tests'] : [];
    return [
        'exitCode' => $result['exitCode'],
        'wallMs' => $result['wallMs'],
        'cpuMs' => $result['cpuMs'],
        'selectedFiles' => count(is_array($selection['files'] ?? null) ? $selection['files'] : []),
        'plannedTests' => count($tests),
        'fullRun' => (bool) ($selection['fullRun'] ?? false),
        'emptyReason' => isset($report['emptyReason']) ? (string) $report['emptyReason'] : null,
        'output' => $result['stdout'] . $result['stderr'],
        'report' => $report,
    ];
}

/** @return array{exitCode:int,wallMs:float,cpuMs:float,tests:int,passed:int,failed:int,errors:int,artifactRestorations:int,artifactRestorationWallMs:float,output:string,report:array<string,mixed>} */
function cdValidate(string $tree, string $mode, ?string $changedRef, ?string $artifactSchema, string $jsonPath, array $filterFiles = []): array
{
    $command = [
        'php',
        'vendor/bin/kaly-tests',
        'run',
        '--bootstrap=vendor/autoload.php',
        '--tests=tests/Integration',
        '--json=' . $jsonPath,
    ];
    if ($mode === 'changed') {
        if ($changedRef === null) {
            throw new CdException('changed validation requires a reference');
        }
        $command[] = '--changed=' . $changedRef;
    } elseif ($mode === 'filter') {
        if ($filterFiles === []) {
            throw new CdException('filter validation requires selected files');
        }
        $quoted = array_map(static fn (string $file): string => preg_quote($file, '/'), $filterFiles);
        $command[] = '--filter=/^(' . implode('|', $quoted) . ')::/';
    } elseif ($mode !== 'full') {
        throw new CdException('unknown validation mode: ' . $mode);
    }
    $env = [
        'HEAVY_WORLD_PROFILE' => 'small',
        'HEAVY_WORLD_STRATEGY' => 'c',
    ];
    if ($artifactSchema !== null) {
        $env['HEAVY_WORLD_REFERENCE_ARTIFACT_SCHEMA'] = $artifactSchema;
    }
    $result = cdRun($command, $tree, $env, true);
    $report = [];
    if (is_file($jsonPath)) {
        $decoded = json_decode((string) file_get_contents($jsonPath), true);
        if (is_array($decoded)) {
            $report = $decoded;
        }
    }
    $summary = is_array($report['totals'] ?? null) ? $report['totals'] : [];
    $resourceStats = is_array($report['resourceStats'] ?? null) ? $report['resourceStats'] : [];
    $sharedWorldStats = is_array($resourceStats['HeavyWorld\\Infra\\SharedWorld'] ?? null) ? $resourceStats['HeavyWorld\\Infra\\SharedWorld'] : [];
    $failedTests = [];
    foreach ((is_array($report['tests'] ?? null) ? $report['tests'] : []) as $test) {
        if (in_array($test['status'] ?? null, ['failed', 'error'], true) && is_string($test['id'] ?? null)) {
            $failedTests[] = $test['id'];
        }
    }
    return [
        'exitCode' => $result['exitCode'],
        'wallMs' => $result['wallMs'],
        'cpuMs' => $result['cpuMs'],
        'tests' => (int) ($summary['expected'] ?? 0),
        'passed' => (int) ($summary['passed'] ?? 0),
        'failed' => (int) ($summary['failed'] ?? 0),
        'errors' => (int) ($summary['error'] ?? 0),
        'failedTests' => $failedTests,
        'artifactRestorations' => (int) ($sharedWorldStats['acquisitions'] ?? 0),
        'artifactRestorationWallMs' => (float) ($sharedWorldStats['acquisitionMs'] ?? 0.0),
        'output' => $result['stdout'] . $result['stderr'],
        'report' => $report,
    ];
}

/** @return array{clean:bool,conflictedFiles:list<string>,head:string,output:string} */
function cdMerge(string $tree, string $sourceRef, string $message, array $resolution = []): array
{
    $merge = cdGit($tree, ['merge', '--no-commit', '--no-ff', $sourceRef], true);
    $conflictList = trim(cdGit($tree, ['diff', '--name-only', '--diff-filter=U'], true)['stdout']);
    $conflictedFiles = $conflictList === '' ? [] : array_values(array_filter(explode("\n", $conflictList)));
    $output = $merge['stdout'] . $merge['stderr'];
    if ($conflictedFiles !== []) {
        foreach (($resolution['files'] ?? []) as $file) {
            if (!in_array($file, $conflictedFiles, true)) {
                throw new CdException('Frozen resolution names a non-conflicted file: ' . $file);
            }
            if (($resolution['strategy'] ?? null) !== 'take-task-version') {
                throw new CdException('Unsupported frozen resolution strategy');
            }
            $taskSide = $resolution['taskSide'] ?? 'ours';
            if (!in_array($taskSide, ['ours', 'theirs'], true)) {
                throw new CdException('Frozen task resolution requires taskSide ours or theirs');
            }
            cdGit($tree, ['checkout', '--' . $taskSide, '--', $file]);
            cdGit($tree, ['add', '--', $file]);
        }
        $remaining = trim(cdGit($tree, ['diff', '--name-only', '--diff-filter=U'], true)['stdout']);
        if ($remaining !== '') {
            cdGit($tree, ['merge', '--abort'], true);
            throw new CdException('Merge has unresolved conflicts after frozen resolution: ' . $remaining);
        }
    }
    if ($merge['exitCode'] !== 0 && $conflictedFiles === []) {
        throw new CdException('git merge failed without textual conflicts: ' . $output);
    }
    cdGit($tree, ['commit', '--quiet', '-m', $message]);
    return [
        'clean' => $conflictedFiles === [],
        'conflictedFiles' => $conflictedFiles,
        'head' => cdHead($tree),
        'output' => $output,
    ];
}

function cdCheckoutNewBranch(string $tree, string $name, string $start): void
{
    cdGit($tree, ['checkout', '--quiet', '-B', $name, $start]);
}


/** Pinned environment/dependency metadata for published probe artifacts. */
function cdMeta(string $root, string $corpusPath): array
{
    $dependencies = [];
    $lockPath = $root . '/composer.lock';
    if (is_file($lockPath)) {
        $lock = json_decode((string) file_get_contents($lockPath), true);
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
            $name = $package['name'] ?? null;
            if (in_array($name, ['lekoala/kaly-db', 'lekoala/kaly-tests', 'carthage-software/mago'], true)) {
                $dependencies[$name] = (string) ($package['version'] ?? 'unknown');
            }
        }
    }
    $postgres = 'unknown';
    try {
        $postgres = (string) cdAdminPdo()->query('SHOW server_version')->fetchColumn();
    } catch (Throwable) {
        // Keep metadata collection secondary to the experiment harness.
    }
    return [
        'php' => PHP_VERSION,
        'postgresql' => $postgres,
        'dependencies' => $dependencies,
        'corpusSha256' => hash_file('sha256', $corpusPath),
        'workerCount' => 1,
        'profile' => 'small',
        'testSuite' => 'tests/Integration',
    ];
}

function cdWriteJson(string $path, array $data): void
{
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0777, true)) {
        throw new CdException('Cannot create output directory: ' . $directory);
    }
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
}
