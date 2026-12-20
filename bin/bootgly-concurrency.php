<?php

declare(strict_types=1);

/*
 * Bootgly server-shaped concurrency probe: external loopback HTTP clients,
 * one serving worker, exact response identity and server-process-tree CPU/RSS.
 */

if (PHP_VERSION_ID < 80600) {
    fwrite(STDERR, "bootgly-concurrency requires PHP 8.6+\n");
    exit(2);
}

$options = getopt('', [
    'sizes::',
    'scenarios::',
    'backends::',
    'cycles::',
    'idle-ms::',
    'repetitions::',
    'timeout-ms::',
    'out::',
    'sample',
    'backend::',
    'size::',
    'scenario::',
    'repetition::',
]);

function opt(array $options, string $name, mixed $default): mixed
{
    return array_key_exists($name, $options) && $options[$name] !== false ? $options[$name] : $default;
}

/** @return list<int> */
function parseIntList(string $value): array
{
    return array_values(array_map('intval', array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== '')));
}

/** @return list<string> */
function parseStringList(string $value): array
{
    return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
}

if (isset($options['sample'])) {
    $sample = runSample(
        (string) opt($options, 'backend', 'poll'),
        (int) opt($options, 'size', 64),
        (string) opt($options, 'scenario', 'sparse-long'),
        (int) opt($options, 'cycles', 32),
        (int) opt($options, 'idle-ms', 250),
        (int) opt($options, 'timeout-ms', 5000),
        (int) opt($options, 'repetition', 0),
    );
    echo json_encode($sample, JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

$sizes = parseIntList((string) opt($options, 'sizes', '64,256,448'));
$scenarios = parseStringList((string) opt($options, 'scenarios', 'sparse-long,dense-long,sparse-churn'));
$backends = parseStringList((string) opt($options, 'backends', 'select,poll'));
$cycles = (int) opt($options, 'cycles', 32);
$idleMs = (int) opt($options, 'idle-ms', 250);
$repetitions = (int) opt($options, 'repetitions', 3);
$timeoutMs = (int) opt($options, 'timeout-ms', 5000);
$out = (string) opt($options, 'out', 'benchmarks/results/bootgly-concurrency-php86.json');

foreach (array_merge($sizes, [$cycles, $idleMs, $repetitions, $timeoutMs]) as $value) {
    if ($value <= 0) {
        throw new InvalidArgumentException('sizes, cycles, idle time and repetitions must be positive');
    }
}
foreach ($backends as $backend) {
    if (!in_array($backend, ['select', 'poll'], true)) {
        throw new InvalidArgumentException('unknown backend: ' . $backend);
    }
}
foreach ($scenarios as $scenario) {
    scenarioDefinition($scenario);
}

$started = microtime(true);
$samples = [];
foreach ($sizes as $size) {
    foreach ($scenarios as $scenario) {
        foreach ($backends as $backend) {
            for ($repetition = 0; $repetition < $repetitions; $repetition++) {
                $samples[] = runChildSample($backend, $size, $scenario, $cycles, $idleMs, $timeoutMs, $repetition);
                $last = end($samples);
                fwrite(STDERR, sprintf(
                    "%s %s size=%d rep=%d correct=%s\n",
                    $scenario,
                    $backend,
                    $size,
                    $repetition,
                    is_array($last) && ($last['correct'] ?? false) ? 'yes' : 'no',
                ));
            }
        }
    }
}

$artifact = [
    'suite' => 'bootgly-concurrency',
    'phase' => 'phase-c-server-shaped-concurrency',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'php' => PHP_VERSION,
        'runtimeImage' => getenv('HWXP_RUNTIME_IMAGE') ?: null,
        'baseRuntimeImage' => 'php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8',
        'sapi' => PHP_SAPI,
        'os' => PHP_OS_FAMILY,
        'effectiveUid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
        'bootgly' => bootglyPackageIdentity(),
        'openFileLimit' => openFileLimit(),
    ],
    'configuration' => [
        'sizes' => $sizes,
        'scenarios' => $scenarios,
        'scenarioDefinitions' => array_combine($scenarios, array_map(scenarioDefinition(...), $scenarios)),
        'backends' => $backends,
        'cycles' => $cycles,
        'idleMs' => $idleMs,
        'repetitions' => $repetitions,
        'timeoutMs' => $timeoutMs,
        'workers' => 1,
        'controlConnections' => 1,
        'protocol' => 'HTTP/1.1 loopback; exact URI echo; clients outside the measured server process tree',
    ],
    'samples' => $samples,
    'summary' => summarizeSamples($samples),
    'wallMs' => round((microtime(true) - $started) * 1000, 3),
];

$dir = dirname($out);
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
$written = file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
if ($written === false) {
    throw new RuntimeException('unable to write artifact: ' . $out);
}
echo 'wrote ', $out, "\n";

/** @return array{activityDenominator:int,lifetime:int,label:string} */
function scenarioDefinition(string $scenario): array
{
    return match ($scenario) {
        'sparse-long' => ['activityDenominator' => 16, 'lifetime' => 64, 'label' => 'sparse activity, long-lived keep-alive connections'],
        'dense-long' => ['activityDenominator' => 1, 'lifetime' => 64, 'label' => 'dense activity, long-lived keep-alive connections'],
        'sparse-churn' => ['activityDenominator' => 16, 'lifetime' => 1, 'label' => 'sparse activity, replacement every cycle'],
        default => throw new InvalidArgumentException('unknown scenario: ' . $scenario),
    };
}

/** @return array{name:string,version:string,reference:string} */
function bootglyPackageIdentity(): array
{
    $lockFile = dirname(__DIR__) . '/experiments/bootgly-concurrency/composer.lock';
    $lock = json_decode((string) file_get_contents($lockFile), true);
    foreach (($lock['packages'] ?? []) as $package) {
        if (($package['name'] ?? null) === 'bootgly/bootgly') {
            return [
                'name' => 'bootgly/bootgly',
                'version' => (string) ($package['version'] ?? 'unknown'),
                'reference' => (string) ($package['source']['reference'] ?? 'unknown'),
            ];
        }
    }
    return ['name' => 'bootgly/bootgly', 'version' => 'unknown', 'reference' => 'unknown'];
}

/** @return array{soft:string,hard:string} */
function openFileLimit(): array
{
    $line = '';
    foreach (file('/proc/self/limits') ?: [] as $candidate) {
        if (str_starts_with($candidate, 'Max open files')) {
            $line = $candidate;
            break;
        }
    }
    $parts = preg_split('/\s+/', trim(preg_replace('/^Max open files\s+/', '', $line) ?: '')) ?: [];
    return ['soft' => $parts[0] ?? 'unknown', 'hard' => $parts[1] ?? 'unknown'];
}

function runChildSample(string $backend, int $size, string $scenario, int $cycles, int $idleMs, int $timeoutMs, int $repetition): array
{
    $command = [
        PHP_BINARY,
        __FILE__,
        '--sample',
        '--backend=' . $backend,
        '--size=' . $size,
        '--scenario=' . $scenario,
        '--cycles=' . $cycles,
        '--idle-ms=' . $idleMs,
        '--timeout-ms=' . $timeoutMs,
        '--repetition=' . $repetition,
    ];
    $process = proc_open($command, [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        return childFailure($backend, $size, $scenario, $repetition, 'unable to start child process');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $line = trim((string) $stdout);
    $sample = json_decode($line, true);
    if ($status !== 0 || !is_array($sample)) {
        return childFailure($backend, $size, $scenario, $repetition, 'child exited with status ' . $status, [
            'stdout' => substr($line, -1000),
            'stderr' => substr((string) $stderr, -2000),
        ]);
    }
    return $sample;
}

function childFailure(string $backend, int $size, string $scenario, int $repetition, string $message, array $extra = []): array
{
    return [
        'backend' => $backend,
        'size' => $size,
        'scenario' => $scenario,
        'repetition' => $repetition,
        'correct' => false,
        'failure' => ['phase' => 'child', 'message' => $message] + $extra,
    ];
}

function reservePort(): int
{
    $reservation = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!is_resource($reservation)) {
        throw new RuntimeException('unable to reserve loopback port: ' . $errstr);
    }
    $name = stream_socket_get_name($reservation, false);
    fclose($reservation);
    if (!is_string($name) || !str_contains($name, ':')) {
        throw new RuntimeException('unable to inspect reserved loopback port');
    }
    return (int) substr($name, (int) strrpos($name, ':') + 1);
}

function runSample(string $backend, int $size, string $scenario, int $cycles, int $idleMs, int $timeoutMs, int $repetition): array
{
    $wallStarted = microtime(true);
    $cpuStarted = cpuMs();
    $definition = scenarioDefinition($scenario);
    $active = max(1, intdiv($size + $definition['activityDenominator'] - 1, $definition['activityDenominator']));
    $sample = [
        'backend' => $backend,
        'size' => $size,
        'scenario' => $scenario,
        'activityDenominator' => $definition['activityDenominator'],
        'lifetime' => $definition['lifetime'],
        'activePerCycle' => $active,
        'cycles' => $cycles,
        'repetition' => $repetition,
        'correct' => false,
    ];

    $port = reservePort();
    $server = null;
    $serverPid = null;
    $clients = [];
    $controlSocket = null;
    $logBase = sys_get_temp_dir() . '/bootgly-concurrency-' . getmypid() . '-' . $backend . '-' . $scenario . '-' . $size . '-' . $repetition;

    try {
        [$server, $serverPid] = startServer($backend, $port, $logBase);
        waitForServer($port, 5.0);
        $controlSocket = openControlSocket($port);
        $meta = controlRequest($controlSocket, $port, '/__bootgly-meta', 3.0);
        $metaBody = json_decode($meta['body'], true);
        $sample['serverIdentity'] = [
            'rootPid' => $serverPid,
            'loop' => is_array($metaBody) ? ($metaBody['loop'] ?? null) : null,
            'kernel' => is_array($metaBody) ? ($metaBody['kernel'] ?? null) : null,
            'workerPid' => is_array($metaBody) ? ($metaBody['workerPid'] ?? null) : null,
            'metaStatus' => $meta['status'],
        ];
        for ($i = 0; $i < 5; $i++) {
            $warm = controlRequest($controlSocket, $port, '/probe/warmup', 3.0);
            if ($warm['status'] !== 200 || $warm['body'] !== '/probe/warmup') {
                throw new RuntimeException('warmup response identity failed');
            }
        }

        $clkTck = clockTicksPerSecond();
        $beforePool = serverTreeStats($serverPid, $clkTck);
        $setupStartProbe = controlRequest($controlSocket, $port, '/__bootgly-meta', 3.0);
        $poolStarted = microtime(true);
        for ($index = 0; $index < $size; $index++) {
            $clients[$index] = connectClient($port, $index);
        }
        usleep(100000);
        $setupEndProbe = controlRequest($controlSocket, $port, '/__bootgly-meta', 3.0);
        $setupWallMs = (microtime(true) - $poolStarted) * 1000;
        $afterPool = serverTreeStats($serverPid, $clkTck);

        // Calibrate the control probe only after the client pool exists: for a
        // scanning loop, probe cost is itself cardinality-dependent. Each
        // bracketed phase below subtracts one such probe round trip. The final
        // calibration probe is the idle-start measurement, so calibration work
        // remains outside the idle interval.
        $calibrationCosts = [];
        // Discard the transition interval: it can contain tail work from the
        // connection-pool setup rather than steady-state probe cost.
        $calibrationPrevious = controlRequest($controlSocket, $port, '/__bootgly-meta', 3.0);
        for ($i = 0; $i < 5; $i++) {
            $calibrationNext = controlRequest($controlSocket, $port, '/__bootgly-meta', 3.0);
            $calibrationCosts[] = workerCpuDelta($calibrationNext, $calibrationPrevious);
            $calibrationPrevious = $calibrationNext;
        }
        $controlCpuMs = (float) median($calibrationCosts);
        $sample['control'] = [
            'cpuCostMs' => round($controlCpuMs, 3),
            'cpuCostSamplesMs' => array_map(static fn (float $value): float => round($value, 3), $calibrationCosts),
            'persistentConnection' => true,
            'calibratedAtClientCardinality' => $size,
        ];
        $idleStartProbe = $calibrationPrevious;
        $setupRawCpuMs = workerCpuDelta($setupEndProbe, $setupStartProbe);
        $sample['setup'] = [
            'wallMs' => round($setupWallMs, 3),
            'serverCpuMs' => round($afterPool['cpuMs'] - $beforePool['cpuMs'], 3),
            'workerCpuRawMs' => round($setupRawCpuMs, 3),
            'workerCpuMs' => round($setupRawCpuMs - $controlCpuMs, 3),
            'serverMemoryBytes' => $afterPool['memoryBytes'],
            'workerMemoryBytes' => probeInt($setupEndProbe, 'workerMemoryBytes'),
            'workerPeakMemoryBytes' => probeInt($setupEndProbe, 'workerPeakMemoryBytes'),
            'workerMemoryAllocatedBytes' => probeInt($setupEndProbe, 'workerMemoryAllocatedBytes'),
            'serverProcesses' => $afterPool['processes'],
        ];

        $idleBefore = serverTreeStats($serverPid, $clkTck);
        usleep($idleMs * 1000);
        $idleEndProbe = controlRequest($controlSocket, $port, '/__bootgly-meta', 3.0);
        $idleAfter = serverTreeStats($serverPid, $clkTck);
        $idleRawCpuMs = workerCpuDelta($idleEndProbe, $idleStartProbe);
        $sample['idle'] = [
            'wallMs' => $idleMs,
            'serverCpuMs' => round($idleAfter['cpuMs'] - $idleBefore['cpuMs'], 3),
            'workerCpuRawMs' => round($idleRawCpuMs, 3),
            'workerCpuMs' => round($idleRawCpuMs - $controlCpuMs, 3),
        ];

        $workloadWallStarted = microtime(true);
        $workloadCpuBefore = serverTreeStats($serverPid, $clkTck);
        $memoryPeak = $workloadCpuBefore['memoryBytes'];
        $responses = 0;
        $responseBytes = 0;
        $replacements = 0;
        $expectedResponses = $active * $cycles;
        $expectedReplacements = expectedReplacementCount($size, $definition['lifetime'], $cycles);
        $ages = [];
        for ($index = 0; $index < $size; $index++) {
            $ages[$index] = $index % $definition['lifetime'];
        }

        for ($cycle = 0; $cycle < $cycles; $cycle++) {
            $expired = [];
            for ($index = 0; $index < $size; $index++) {
                $ages[$index]++;
                if ($ages[$index] >= $definition['lifetime']) {
                    $expired[] = $index;
                    $ages[$index] = 0;
                }
            }
            if ($expired !== []) {
                replaceClients($clients, $expired, $port);
                $replacements += count($expired);
            }

            $offset = ($cycle * $active) % $size;
            $requests = [];
            for ($i = 0; $i < $active; $i++) {
                $index = ($offset + $i) % $size;
                $path = probePath($index, $cycle);
                $requests[$index] = [
                    'wire' => httpRequest($path, $port),
                    'path' => $path,
                ];
            }
            $batch = exchangeBatch($clients, $requests, $timeoutMs / 1000);
            $responses += $batch['responses'];
            $responseBytes += $batch['responseBytes'];
            $current = serverTreeStats($serverPid, $clkTck);
            $memoryPeak = max($memoryPeak, $current['memoryBytes']);
        }

        $workloadWallMs = (microtime(true) - $workloadWallStarted) * 1000;
        $workloadEndProbe = controlRequest($controlSocket, $port, '/__bootgly-meta', 3.0);
        $workloadCpuAfter = serverTreeStats($serverPid, $clkTck);
        $memoryPeak = max($memoryPeak, $workloadCpuAfter['memoryBytes']);
        $workloadRawCpuMs = workerCpuDelta($workloadEndProbe, $idleEndProbe);
        $sample['workload'] = [
            'wallMs' => round($workloadWallMs, 3),
            'serverCpuMs' => round($workloadCpuAfter['cpuMs'] - $workloadCpuBefore['cpuMs'], 3),
            'workerCpuRawMs' => round($workloadRawCpuMs, 3),
            'workerCpuMs' => round($workloadRawCpuMs - $controlCpuMs, 3),
            'serverMemoryPeakBytes' => $memoryPeak,
            'serverMemoryAfterBytes' => $workloadCpuAfter['memoryBytes'],
            'workerMemoryBytes' => probeInt($workloadEndProbe, 'workerMemoryBytes'),
            'workerPeakMemoryBytes' => probeInt($workloadEndProbe, 'workerPeakMemoryBytes'),
            'workerMemoryAllocatedBytes' => probeInt($workloadEndProbe, 'workerMemoryAllocatedBytes'),
            'responses' => $responses,
            'responseBytes' => $responseBytes,
            'replacements' => $replacements,
        ];
        $sample['verification'] = [
            'expectedResponses' => $expectedResponses,
            'actualResponses' => $responses,
            'responsesMatch' => $responses === $expectedResponses,
            'expectedReplacements' => $expectedReplacements,
            'actualReplacements' => $replacements,
            'replacementsMatch' => $replacements === $expectedReplacements,
        ];

        $sample['edgeValidation'] = runEdgeValidation($port);
        $sample['correct'] = $sample['verification']['responsesMatch']
            && $sample['verification']['replacementsMatch']
            && ($sample['edgeValidation']['partialRequestOk'] ?? false)
            && ($sample['edgeValidation']['abortSurvivedOk'] ?? false)
            && serverIdentityMatches($backend, $sample['serverIdentity']);
    } catch (Throwable $e) {
        $sample['failure'] = [
            'type' => $e::class,
            'message' => $e->getMessage(),
        ];
        $sample['correct'] = false;
    } finally {
        foreach ($clients as $client) {
            if (is_resource($client['socket'])) {
                fclose($client['socket']);
            }
        }
        if (is_resource($controlSocket)) {
            fclose($controlSocket);
        }
        if (is_resource($server)) {
            stopServer($server, $serverPid);
        }
        $sample['logs'] = [
            'stdoutTail' => tailFile($logBase . '.out'),
            'stderrTail' => tailFile($logBase . '.err'),
        ];
    }

    $sample['process'] = [
        'wallMs' => round((microtime(true) - $wallStarted) * 1000, 3),
        'cpuMs' => round(cpuMs() - $cpuStarted, 3),
        'peakMemoryBytes' => memory_get_peak_usage(true),
    ];
    return $sample;
}

function serverIdentityMatches(string $backend, ?array $identity): bool
{
    if (!is_array($identity)) {
        return false;
    }
    if ($backend === 'select') {
        return ($identity['loop'] ?? null) === 'Bootgly\\WPI\\Events\\Select';
    }
    return ($identity['loop'] ?? null) === 'Bootgly\\WPI\\Events\\Poll'
        && ($identity['kernel'] ?? null) === 'Epoll';
}

function probePath(int $index, int $cycle): string
{
    return '/probe/' . str_pad((string) $index, 4, '0', STR_PAD_LEFT) . '/' . str_pad((string) $cycle, 4, '0', STR_PAD_LEFT);
}

function httpRequest(string $path, int $port): string
{
    return 'GET ' . $path . " HTTP/1.1\r\nHost: 127.0.0.1:" . $port . "\r\n\r\n";
}

function cpuMs(): float
{
    $usage = getrusage();
    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
        + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000;
}

function clockTicksPerSecond(): int
{
    $value = trim((string) shell_exec('getconf CLK_TCK 2>/dev/null'));
    return max(1, (int) $value ?: 100);
}

/** @return array{0:resource,1:int} */
function startServer(string $backend, int $port, string $logBase): array
{
    $process = proc_open([
        PHP_BINARY,
        dirname(__DIR__) . '/bin/bootgly-server.php',
        '--backend=' . $backend,
        '--port=' . $port,
    ], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $logBase . '.out', 'ab'],
        2 => ['file', $logBase . '.err', 'ab'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('unable to start Bootgly server process');
    }
    $status = proc_get_status($process);
    return [$process, (int) $status['pid']];
}

function waitForServer(int $port, float $timeoutS): void
{
    $deadline = microtime(true) + $timeoutS;
    do {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);
        if (is_resource($socket)) {
            fclose($socket);
            return;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Bootgly server did not accept loopback connections within ' . $timeoutS . 's');
}

function connectClient(int $port, int $index): array
{
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1.0);
    if (!is_resource($socket)) {
        throw new RuntimeException('client connect failed at index ' . $index . ': ' . $errstr . ' (' . $errno . ')');
    }
    stream_set_blocking($socket, false);
    return [
        'socket' => $socket,
        'readBuffer' => '',
    ];
}

/** @param array<int,array{socket:mixed,readBuffer:string}> $clients */
function replaceClients(array &$clients, array $indexes, int $port): void
{
    foreach ($indexes as $index) {
        if (is_resource($clients[$index]['socket'])) {
            fclose($clients[$index]['socket']);
        }
    }
    foreach ($indexes as $index) {
        $clients[$index] = connectClient($port, $index);
    }
}

/** @return array{responses:int,responseBytes:int} */
function exchangeBatch(array &$clients, array $requests, float $timeoutS): array
{
    $deadline = microtime(true) + $timeoutS;
    $states = [];
    foreach ($requests as $index => $request) {
        $states[$index] = [
            'write' => $request['wire'],
            'offset' => 0,
            'read' => '',
            'path' => $request['path'],
            'done' => false,
        ];
    }

    // Write the whole small request batch before reading any response. This
    // keeps the intended synchronized server wakeup shape from depending on
    // whether the client harness happens to interleave early reads with later
    // writes on a multi-core loopback machine.
    while (microtime(true) < $deadline) {
        $writes = [];
        $indexById = [];
        foreach ($states as $index => &$state) {
            if ($state['offset'] >= strlen($state['write'])) {
                continue;
            }
            $socket = $clients[$index]['socket'];
            if (!is_resource($socket)) {
                throw new RuntimeException('client socket closed before write at index ' . $index);
            }
            $remaining = substr($state['write'], $state['offset']);
            $written = @fwrite($socket, $remaining);
            if ($written === false) {
                throw new RuntimeException('client write failed at index ' . $index);
            }
            $state['offset'] += $written;
            if ($state['offset'] < strlen($state['write'])) {
                $writes[] = $socket;
                $indexById[(int) $socket] = $index;
            }
        }
        unset($state);
        if ($writes === []) {
            break;
        }

        $reads = [];
        $except = null;
        $ready = @stream_select($reads, $writes, $except, 0, 100000);
        if ($ready === false) {
            throw new RuntimeException('client stream_select failed during request writes');
        }
    }

    foreach ($states as $index => $state) {
        if ($state['offset'] < strlen($state['write'])) {
            throw new RuntimeException('request write timed out at index ' . $index);
        }
    }

    $responses = 0;
    $responseBytes = 0;
    while (microtime(true) < $deadline) {
        $reads = [];
        $indexById = [];
        $pending = 0;
        foreach ($states as $index => $state) {
            if ($state['done']) {
                continue;
            }
            $pending++;
            $socket = $clients[$index]['socket'];
            if (!is_resource($socket)) {
                throw new RuntimeException('client socket closed before exchange at index ' . $index);
            }
            $indexById[(int) $socket] = $index;
            $reads[] = $socket;
        }
        if ($pending === 0) {
            return ['responses' => $responses, 'responseBytes' => $responseBytes];
        }

        $writes = [];
        $except = null;
        $ready = @stream_select($reads, $writes, $except, 0, 100000);
        if ($ready === false) {
            throw new RuntimeException('client stream_select failed during exchange');
        }
        if ($ready === 0) {
            continue;
        }

        foreach ($reads as $socket) {
            $index = $indexById[(int) $socket] ?? null;
            if ($index === null || $states[$index]['done']) {
                continue;
            }
            $chunk = @fread($socket, 8192);
            if ($chunk === false) {
                throw new RuntimeException('client read failed at index ' . $index);
            }
            if ($chunk === '') {
                if (feof($socket)) {
                    throw new RuntimeException('server closed before the exact response at index ' . $index);
                }
                continue;
            }
            $states[$index]['read'] .= $chunk;
            $parsed = parseHttpResponse($states[$index]['read']);
            if ($parsed === null) {
                continue;
            }
            if ($parsed['status'] !== 200) {
                throw new RuntimeException('unexpected status ' . $parsed['status'] . ' at index ' . $index);
            }
            if ($parsed['body'] !== $states[$index]['path']) {
                throw new RuntimeException('response identity mismatch at index ' . $index . ': got ' . $parsed['body']);
            }
            if ($parsed['remaining'] !== '') {
                throw new RuntimeException('unexpected bytes after response at index ' . $index);
            }
            $states[$index]['done'] = true;
            $responses++;
            $responseBytes += $parsed['bytes'];
        }
    }

    throw new RuntimeException('exchange timed out after ' . $timeoutS . 's');
}

/** @return null|array{status:int,body:string,bytes:int,remaining:string} */
function parseHttpResponse(string $buffer): ?array
{
    $headerEnd = strpos($buffer, "\r\n\r\n");
    if ($headerEnd === false) {
        return null;
    }
    $head = substr($buffer, 0, $headerEnd);
    $lines = explode("\r\n", $head);
    if (!preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})\b#', $lines[0], $statusMatch)) {
        throw new RuntimeException('malformed HTTP response status line: ' . $lines[0]);
    }
    $contentLength = null;
    foreach (array_slice($lines, 1) as $line) {
        if (stripos($line, 'Content-Length:') === 0) {
            $contentLength = (int) trim(substr($line, 15));
        }
    }
    if ($contentLength === null) {
        throw new RuntimeException('HTTP response has no Content-Length');
    }
    $bodyStart = $headerEnd + 4;
    $total = $bodyStart + $contentLength;
    if (strlen($buffer) < $total) {
        return null;
    }
    return [
        'status' => (int) $statusMatch[1],
        'body' => substr($buffer, $bodyStart, $contentLength),
        'bytes' => $total,
        'remaining' => substr($buffer, $total),
    ];
}

/** @return resource */
function openControlSocket(int $port)
{
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1.0);
    if (!is_resource($socket)) {
        throw new RuntimeException('control connect failed: ' . $errstr . ' (' . $errno . ')');
    }
    stream_set_timeout($socket, 3);
    return $socket;
}

/** @return array{status:int,body:string,bytes:int} */
function controlRequest(mixed $socket, int $port, string $path, float $timeoutS): array
{
    if (!is_resource($socket)) {
        throw new RuntimeException('control socket is closed');
    }
    $request = httpRequest($path, $port);
    $offset = 0;
    while ($offset < strlen($request)) {
        $written = fwrite($socket, substr($request, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('control write failed');
        }
        $offset += $written;
    }

    $buffer = '';
    $deadline = microtime(true) + $timeoutS;
    while (microtime(true) < $deadline) {
        $chunk = fread($socket, 8192);
        if ($chunk === false) {
            throw new RuntimeException('control read failed');
        }
        $buffer .= $chunk;
        $parsed = parseHttpResponse($buffer);
        if ($parsed !== null) {
            if ($parsed['remaining'] !== '') {
                throw new RuntimeException('control response carried unexpected pipelined bytes');
            }
            return ['status' => $parsed['status'], 'body' => $parsed['body'], 'bytes' => $parsed['bytes']];
        }
        if ($chunk === '' && feof($socket)) {
            break;
        }
    }
    throw new RuntimeException('control response incomplete for ' . $path);
}

function probeArray(array $response): array
{
    $decoded = json_decode($response['body'], true);
    if (!is_array($decoded)) {
        throw new RuntimeException('control probe body is not a JSON object');
    }
    return $decoded;
}

function probeInt(array $response, string $key): int
{
    $decoded = probeArray($response);
    return (int) ($decoded[$key] ?? 0);
}

function workerCpuDelta(array $end, array $start): float
{
    $endProbe = probeArray($end);
    $startProbe = probeArray($start);
    return (float) ($endProbe['workerCpuMs'] ?? 0) - (float) ($startProbe['workerCpuMs'] ?? 0);
}

/** @return array{status:int,body:string,bytes:int} */
function roundTrip(int $port, string $path, float $timeoutS): array
{
    $socket = openControlSocket($port);
    try {
        return controlRequest($socket, $port, $path, $timeoutS);
    } finally {
        fclose($socket);
    }
}

/** @return array{partialRequestOk:bool,abortSurvivedOk:bool} */
function runEdgeValidation(int $port): array
{
    $partialOk = false;
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1.0);
    if (is_resource($socket)) {
        stream_set_timeout($socket, 3);
        $request = httpRequest('/probe/partial', $port);
        $split = intdiv(strlen($request), 2);
        fwrite($socket, substr($request, 0, $split));
        usleep(50000);
        fwrite($socket, substr($request, $split));
        $buffer = '';
        $deadline = microtime(true) + 3;
        while (microtime(true) < $deadline) {
            $chunk = fread($socket, 8192);
            if ($chunk === false) {
                break;
            }
            $buffer .= $chunk;
            $parsed = parseHttpResponse($buffer);
            if ($parsed !== null) {
                $partialOk = $parsed['status'] === 200 && $parsed['body'] === '/probe/partial';
                break;
            }
            if ($chunk === '' && feof($socket)) {
                break;
            }
        }
        fclose($socket);
    }

    $abort = @stream_socket_client('tcp://127.0.0.1:' . $port, $abortErrno, $abortErrstr, 1.0);
    if (is_resource($abort)) {
        fwrite($abort, substr(httpRequest('/probe/abort', $port), 0, 12));
        fclose($abort);
    }
    usleep(50000);
    $abortOk = false;
    try {
        $after = roundTrip($port, '/probe/after-abort', 3.0);
        $abortOk = $after['status'] === 200 && $after['body'] === '/probe/after-abort';
    } catch (Throwable) {
        $abortOk = false;
    }

    return ['partialRequestOk' => $partialOk, 'abortSurvivedOk' => $abortOk];
}

/** @return array{cpuMs:float,memoryBytes:int,processes:int} */
function serverTreeStats(int $rootPid, int $clkTck): array
{
    $rows = [];
    foreach (glob('/proc/[0-9]*') ?: [] as $path) {
        $pid = (int) basename($path);
        $stat = @file_get_contents($path . '/stat');
        if ($stat === false) {
            continue;
        }
        $close = strrpos($stat, ')');
        if ($close === false) {
            continue;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 1))) ?: [];
        if (count($fields) < 13) {
            continue;
        }
        $rows[$pid] = [
            'ppid' => (int) $fields[1],
            'ticks' => (int) $fields[11] + (int) $fields[12],
        ];
    }

    $included = [$rootPid => true];
    do {
        $changed = false;
        foreach ($rows as $pid => $row) {
            if (!isset($included[$pid]) && isset($included[$row['ppid']])) {
                $included[$pid] = true;
                $changed = true;
            }
        }
    } while ($changed);

    $ticks = 0;
    $memory = 0;
    foreach (array_keys($included) as $pid) {
        if (!isset($rows[$pid])) {
            continue;
        }
        $ticks += $rows[$pid]['ticks'];
        $status = @file_get_contents('/proc/' . $pid . '/status');
        if (is_string($status) && preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $match)) {
            $memory += (int) $match[1] * 1024;
        }
    }
    return [
        'cpuMs' => $ticks * 1000 / $clkTck,
        'memoryBytes' => $memory,
        'processes' => count($included),
    ];
}

function stopServer(mixed $process, ?int $rootPid): void
{
    proc_terminate($process, SIGTERM);
    $deadline = microtime(true) + 3;
    do {
        $status = proc_get_status($process);
        if (!($status['running'] ?? false)) {
            proc_close($process);
            return;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    if ($rootPid !== null) {
        killProcessTree($rootPid);
    }
    proc_terminate($process, SIGKILL);
    proc_close($process);
}

function killProcessTree(int $rootPid): void
{
    $children = [];
    foreach (glob('/proc/[0-9]*') ?: [] as $path) {
        $pid = (int) basename($path);
        $stat = @file_get_contents($path . '/stat');
        if ($stat === false) {
            continue;
        }
        $close = strrpos($stat, ')');
        $fields = $close === false ? [] : (preg_split('/\s+/', trim(substr($stat, $close + 1))) ?: []);
        if (count($fields) >= 2) {
            $children[(int) $fields[1]][] = $pid;
        }
    }
    $kill = static function (int $pid) use (&$kill, $children): void {
        foreach ($children[$pid] ?? [] as $child) {
            $kill($child);
        }
        if (function_exists('posix_kill')) {
            @posix_kill($pid, SIGKILL);
        }
    };
    $kill($rootPid);
}

function tailFile(string $path, int $limit = 1000): string
{
    if (!is_file($path)) {
        return '';
    }
    $contents = (string) file_get_contents($path);
    return substr($contents, max(0, strlen($contents) - $limit));
}

function expectedReplacementCount(int $size, int $lifetime, int $cycles): int
{
    $count = 0;
    for ($index = 0; $index < $size; $index++) {
        $age = $index % $lifetime;
        for ($cycle = 0; $cycle < $cycles; $cycle++) {
            $age++;
            if ($age >= $lifetime) {
                $count++;
                $age = 0;
            }
        }
    }
    return $count;
}

function summarizeSamples(array $samples): array
{
    $groups = [];
    foreach ($samples as $sample) {
        if (!isset($sample['backend'], $sample['size'], $sample['scenario'])) {
            continue;
        }
        $key = $sample['size'] . ':' . $sample['scenario'] . ':' . $sample['backend'];
        $groups[$key][] = $sample;
    }

    $summary = [];
    foreach ($groups as $key => $group) {
        [$size, $scenario, $backend] = explode(':', $key, 3);
        $correct = array_values(array_filter($group, static fn (array $sample): bool => ($sample['correct'] ?? false) === true));
        $first = $group[0];
        $summary[] = [
            'size' => (int) $size,
            'scenario' => $scenario,
            'backend' => $backend,
            'samples' => count($group),
            'correctSamples' => count($correct),
            'activityDenominator' => $first['activityDenominator'] ?? null,
            'lifetime' => $first['lifetime'] ?? null,
            'activePerCycle' => $first['activePerCycle'] ?? null,
            'idleServerCpuMsMedian' => median(array_column_filter($correct, ['idle', 'serverCpuMs'])),
            'idleWorkerCpuMsMedian' => median(array_column_filter($correct, ['idle', 'workerCpuMs'])),
            'setupServerCpuMsMedian' => median(array_column_filter($correct, ['setup', 'serverCpuMs'])),
            'setupWorkerCpuMsMedian' => median(array_column_filter($correct, ['setup', 'workerCpuMs'])),
            'workloadServerCpuMsMedian' => median(array_column_filter($correct, ['workload', 'serverCpuMs'])),
            'workloadWorkerCpuMsMedian' => median(array_column_filter($correct, ['workload', 'workerCpuMs'])),
            'workloadWallMsMedian' => median(array_column_filter($correct, ['workload', 'wallMs'])),
            'serverMemoryPeakBytesMedian' => median(array_column_filter($correct, ['workload', 'serverMemoryPeakBytes'])),
            'workerMemoryBytesMedian' => median(array_column_filter($correct, ['workload', 'workerMemoryBytes'])),
            'workerPeakMemoryBytesMedian' => median(array_column_filter($correct, ['workload', 'workerPeakMemoryBytes'])),
            'responsesMedian' => median(array_column_filter($correct, ['workload', 'responses'])),
            'replacementsMedian' => median(array_column_filter($correct, ['workload', 'replacements'])),
        ];
    }
    usort($summary, static fn (array $a, array $b): int => [$a['size'], $a['scenario'], $a['backend']] <=> [$b['size'], $b['scenario'], $b['backend']]);
    return $summary;
}

function array_column_filter(array $rows, array $path): array
{
    $values = [];
    foreach ($rows as $row) {
        $value = $row;
        foreach ($path as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                continue 2;
            }
            $value = $value[$part];
        }
        if (is_numeric($value)) {
            $values[] = (float) $value;
        }
    }
    return $values;
}

function median(array $values): ?float
{
    if ($values === []) {
        return null;
    }
    sort($values);
    $count = count($values);
    $middle = intdiv($count, 2);
    if ($count % 2 === 1) {
        return round($values[$middle], 4);
    }
    return round(($values[$middle - 1] + $values[$middle]) / 2, 4);
}
