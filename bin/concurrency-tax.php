<?php

declare(strict_types=1);

/**
 * Phase-A feasibility probe for The Concurrency Tax.
 *
 * The probe is deliberately independent from an HTTP server or framework. It
 * compares watcher/scanner mechanics over the same loopback TCP connections:
 * stream_select(), Io\Poll with the portable poll backend, and Io\Poll with
 * epoll. Timings are local supporting evidence; correctness and structural
 * counters are primary.
 */

$options = getopt('', [
    'sizes::',
    'active::',
    'waves::',
    'idle-rounds::',
    'churn-rounds::',
    'churn-count::',
    'repetitions::',
    'timeout-us::',
    'out::',
    'sample',
    'variant::',
    'size::',
    'repetition::',
    'variants::',
]);

if (isset($options['sample'])) {
    $sample = runSample(
        (string) opt($options, 'variant', 'stream-select'),
        (int) opt($options, 'size', 32),
        (int) opt($options, 'active', 16),
        (int) opt($options, 'waves', 2),
        (int) opt($options, 'idle-rounds', 3),
        (int) opt($options, 'churn-rounds', 2),
        (int) opt($options, 'churn-count', 8),
        (int) opt($options, 'timeout-us', 1000),
        (int) opt($options, 'repetition', 0),
    );
    echo json_encode($sample, JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

$sizes = parseIntList((string) opt($options, 'sizes', '64,256,448,1024'));
$active = (int) opt($options, 'active', 32);
$waves = (int) opt($options, 'waves', 5);
$idleRounds = (int) opt($options, 'idle-rounds', 5);
$churnRounds = (int) opt($options, 'churn-rounds', 3);
$churnCount = (int) opt($options, 'churn-count', 16);
$repetitions = (int) opt($options, 'repetitions', 3);
$timeoutUs = (int) opt($options, 'timeout-us', 1000);
$out = (string) opt($options, 'out', 'benchmarks/results/concurrency-tax.json');
$variants = parseStringList((string) opt($options, 'variants', 'stream-select,io-poll-poll,io-poll-epoll'));
foreach ($variants as $variantName) {
    if (!in_array($variantName, ['stream-select', 'io-poll-poll', 'io-poll-epoll'], true)) {
        throw new InvalidArgumentException('unknown variant: ' . $variantName);
    }
}

$samples = [];
$executionIndex = 0;
$started = microtime(true);
for ($repetition = 0; $repetition < $repetitions; $repetition++) {
    // Rotate variant order across repetitions to reduce fixed-order bias.
    $orderedVariants = [];
    for ($i = 0; $i < count($variants); $i++) {
        $orderedVariants[] = $variants[($i + $repetition) % count($variants)];
    }
    foreach ($sizes as $size) {
        foreach ($orderedVariants as $variant) {
            $sample = runChildSample($variant, $size, $active, $waves, $idleRounds, $churnRounds, $churnCount, $timeoutUs, $repetition);
            $sample['executionIndex'] = $executionIndex++;
            $samples[] = $sample;
        }
    }
}

$artifact = [
    'suite' => 'concurrency-tax',
    'phase' => 'phase-a-io-multiplexing-feasibility',
    'generatedAt' => gmdate('c'),
    'environment' => environmentFacts(),
    'configuration' => [
        'sizes' => $sizes,
        'activePerWave' => $active,
        'waves' => $waves,
        'idleRounds' => $idleRounds,
        'churnRounds' => $churnRounds,
        'churnCount' => $churnCount,
        'repetitions' => $repetitions,
        'idleTimeoutUs' => $timeoutUs,
        'variants' => $variants,
    ],
    'samples' => $samples,
    'summary' => summarizeSamples($samples),
];
$artifact['wallMs'] = round((microtime(true) - $started) * 1000, 1);

$dir = dirname($out);
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
$written = file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
if ($written === false) {
    throw new RuntimeException('unable to write artifact: ' . $out);
}
echo 'wrote ', $out, "\n";

function opt(array $options, string $name, string|int $default): string
{
    $value = $options[$name] ?? $default;
    return is_array($value) ? (string) end($value) : (string) $value;
}

/** @return list<int> */
function parseIntList(string $value): array
{
    $items = [];
    foreach (explode(',', $value) as $part) {
        $part = trim($part);
        if ($part !== '') {
            $items[] = (int) $part;
        }
    }
    if ($items === []) {
        throw new InvalidArgumentException('at least one integer size is required');
    }
    return $items;
}

/** @return list<string> */
function parseStringList(string $value): array
{
    $items = [];
    foreach (explode(',', $value) as $part) {
        $part = trim($part);
        if ($part !== '') {
            $items[] = $part;
        }
    }
    if ($items === []) {
        throw new InvalidArgumentException('at least one list item is required');
    }
    return $items;
}

function environmentFacts(): array
{
    $backends = [];
    if (enum_exists('Io\\Poll\\Backend')) {
        foreach (\Io\Poll\Backend::getAvailableBackends() as $backend) {
            $backends[] = $backend->name;
        }
    }

    $fdLimit = null;
    $limits = @file_get_contents('/proc/self/limits');
    if (is_string($limits) && preg_match('/Max open files\s+(\S+)\s+(\S+)/', $limits, $m)) {
        $fdLimit = ['soft' => $m[1], 'hard' => $m[2]];
    }

    return [
        'php' => PHP_VERSION,
        'runtimeImage' => getenv('HWXP_RUNTIME_IMAGE') ?: null,
        'sapi' => PHP_SAPI,
        'os' => PHP_OS_FAMILY,
        'ioPollAvailable' => class_exists('Io\\Poll\\Context'),
        'ioPollBackends' => $backends,
        'openFileLimit' => $fdLimit,
    ];
}

function runChildSample(string $variant, int $size, int $active, int $waves, int $idleRounds, int $churnRounds, int $churnCount, int $timeoutUs, int $repetition): array
{
    $command = [
        PHP_BINARY,
        __FILE__,
        '--sample',
        '--variant=' . $variant,
        '--size=' . $size,
        '--active=' . $active,
        '--waves=' . $waves,
        '--idle-rounds=' . $idleRounds,
        '--churn-rounds=' . $churnRounds,
        '--churn-count=' . $churnCount,
        '--timeout-us=' . $timeoutUs,
        '--repetition=' . $repetition,
    ];
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        return processFailure($variant, $size, $repetition, 'unable to start child process');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $decoded = null;
    if (is_string($stdout) && trim($stdout) !== '') {
        $lines = array_values(array_filter(array_map('trim', explode("\n", trim($stdout))), static fn (string $line): bool => $line !== ''));
        $jsonLine = end($lines);
        try {
            $decoded = json_decode((string) $jsonLine, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $decoded = null;
        }
    }
    if (!is_array($decoded)) {
        return processFailure(
            $variant,
            $size,
            $repetition,
            'child did not produce a JSON sample',
            ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr],
        );
    }
    if ($exitCode !== 0) {
        $decoded['processFailure'] = ['exitCode' => $exitCode, 'stderr' => $stderr];
        $decoded['correct'] = false;
    }
    return $decoded;
}

function processFailure(string $variant, int $size, int $repetition, string $message, array $extra = []): array
{
    return [
        'variant' => $variant,
        'size' => $size,
        'repetition' => $repetition,
        'correct' => false,
        'failure' => ['phase' => 'process', 'message' => $message, 'extra' => $extra],
    ];
}

function runSample(string $variant, int $size, int $active, int $waves, int $idleRounds, int $churnRounds, int $churnCount, int $timeoutUs, int $repetition): array
{
    $sample = [
        'variant' => $variant,
        'size' => $size,
        'repetition' => $repetition,
        'correct' => false,
        'failure' => null,
    ];
    $connections = [];
    $state = null;
    $phase = 'setup';
    $wallStarted = microtime(true);
    $cpuStarted = cpuMs();
    $memoryAtProcessStart = memory_get_usage();

    try {
        [$connections, $setupMs] = createConnections($size);
        $sample['setup'] = [
            'connections' => count($connections),
            'wallMs' => round($setupMs, 3),
        ];

        $phase = 'registration';
        $memoryBefore = memory_get_usage();
        $registrationStarted = microtime(true);
        $state = registerWatchers($variant, $connections);
        $registrationMs = (microtime(true) - $registrationStarted) * 1000;
        $memoryAfter = memory_get_usage();
        $sample['registration'] = [
            'wallMs' => round($registrationMs, 3),
            'watchers' => $size,
            'backend' => $state['backend'] ?? null,
        ];
        $sample['memory'] = [
            'beforeConnectionsBytes' => $memoryAtProcessStart,
            'beforeRegistrationBytes' => $memoryBefore,
            'connectionDeltaBytes' => $memoryBefore - $memoryAtProcessStart,
            'afterRegistrationBytes' => $memoryAfter,
            'watcherDeltaBytes' => $memoryAfter - $memoryBefore,
        ];

        $phase = 'idle';
        $sample['idle'] = measureIdle($state, $idleRounds, $timeoutUs);

        $phase = 'wakeup';
        $sample['wakeup'] = measureWakeup($state, min($active, $size), $waves);

        $phase = 'churn';
        $sample['churn'] = measureChurn($state, min($churnCount, $size), $churnRounds);

        $phase = 'verification';
        $expectedBytes = min($active, $size) * $waves;
        $expectedChecksum = expectedChecksum(min($active, $size), $waves);
        $sample['verification'] = [
            'expectedBytes' => $expectedBytes,
            'actualBytes' => $sample['wakeup']['bytesRead'] ?? 0,
            'expectedChecksum' => $expectedChecksum,
            'actualChecksum' => $sample['wakeup']['checksum'] ?? 0,
            'bytesMatch' => ($sample['wakeup']['bytesRead'] ?? 0) === $expectedBytes,
            'checksumMatch' => ($sample['wakeup']['checksum'] ?? 0) === $expectedChecksum,
        ];
        $sample['correct'] = $sample['verification']['bytesMatch'] && $sample['verification']['checksumMatch'];
    } catch (Throwable $e) {
        $sample['failure'] = [
            'phase' => $phase,
            'type' => $e::class,
            'message' => $e->getMessage(),
        ];
        $sample['correct'] = false;
    } finally {
        $cleanupStarted = microtime(true);
        foreach ($connections as $pair) {
            if (is_resource($pair['client'])) {
                fclose($pair['client']);
            }
            if (is_resource($pair['server'])) {
                fclose($pair['server']);
            }
        }
        $sample['cleanup'] = ['wallMs' => round((microtime(true) - $cleanupStarted) * 1000, 3)];
    }

    $sample['process'] = [
        'wallMs' => round((microtime(true) - $wallStarted) * 1000, 3),
        'cpuMs' => round(cpuMs() - $cpuStarted, 3),
        'peakMemoryBytes' => memory_get_peak_usage(true),
    ];
    return $sample;
}

/** @return array{0:list<array{client:mixed,server:mixed}>,1:float} */
function createConnections(int $count): array
{
    $started = microtime(true);
    $listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!is_resource($listener)) {
        throw new RuntimeException('unable to create loopback listener: ' . $errstr . ' (' . $errno . ')');
    }
    $address = stream_socket_get_name($listener, false);
    if (!is_string($address)) {
        fclose($listener);
        throw new RuntimeException('unable to inspect loopback listener address');
    }

    $connections = [];
    try {
        for ($i = 0; $i < $count; $i++) {
            $client = @stream_socket_client($address, $clientErrno, $clientErrstr, 1.0);
            if (!is_resource($client)) {
                throw new RuntimeException('client connect failed at ' . $i . ': ' . $clientErrstr . ' (' . $clientErrno . ')');
            }
            $server = @stream_socket_accept($listener, 1.0);
            if (!is_resource($server)) {
                fclose($client);
                throw new RuntimeException('accept failed at connection ' . $i);
            }
            stream_set_blocking($client, false);
            stream_set_blocking($server, false);
            $connections[] = ['client' => $client, 'server' => $server];
        }
    } finally {
        fclose($listener);
    }

    return [$connections, (microtime(true) - $started) * 1000];
}

function registerWatchers(string $variant, array $connections): array
{
    if ($variant === 'stream-select') {
        $sockets = [];
        $indexByResource = [];
        foreach ($connections as $index => $pair) {
            $sockets[$index] = $pair['server'];
            $indexByResource[(int) $pair['server']] = $index;
        }
        return [
            'variant' => $variant,
            'backend' => 'stream_select',
            'connections' => $connections,
            'sockets' => $sockets,
            'indexByResource' => $indexByResource,
        ];
    }

    if (!in_array($variant, ['io-poll-poll', 'io-poll-epoll'], true)) {
        throw new InvalidArgumentException('unknown variant: ' . $variant);
    }
    if (!class_exists('Io\\Poll\\Context')) {
        throw new RuntimeException('Io\\Poll is unavailable on PHP ' . PHP_VERSION);
    }

    $backendName = $variant === 'io-poll-epoll' ? 'Epoll' : 'Poll';
    $backend = constant('Io\\Poll\\Backend::' . $backendName);
    if (!$backend->isAvailable()) {
        throw new RuntimeException('Io\\Poll backend is unavailable: ' . $backendName);
    }
    $context = new \Io\Poll\Context($backend);
    $watchers = [];
    foreach ($connections as $index => $pair) {
        $watchers[$index] = $context->add(new \StreamPollHandle($pair['server']), [\Io\Poll\Event::Read], $index);
    }

    return [
        'variant' => $variant,
        'backend' => $context->getBackend()->name,
        'connections' => $connections,
        'context' => $context,
        'watchers' => $watchers,
    ];
}

function measureIdle(array $state, int $rounds, int $timeoutUs): array
{
    $wallStarted = microtime(true);
    $cpuStarted = cpuMs();
    $waitMs = 0.0;
    $events = 0;
    $timeouts = 0;
    for ($round = 0; $round < $rounds; $round++) {
        $started = microtime(true);
        $roundEvents = 0;
        if ($state['variant'] === 'stream-select') {
            $read = $state['sockets'];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, $timeoutUs);
            if ($ready === false) {
                throw new RuntimeException(selectFailureMessage());
            }
            $roundEvents = $ready;
        } else {
            $readyEvents = $state['context']->wait(durationFromMicroseconds($timeoutUs));
            $roundEvents = count($readyEvents);
        }
        $events += $roundEvents;
        $waitMs += (microtime(true) - $started) * 1000;
        if ($roundEvents === 0) {
            $timeouts++;
        }
    }

    return [
        'rounds' => $rounds,
        'events' => $events,
        'timeouts' => $timeouts,
        'waitMs' => round($waitMs, 3),
        'wallMs' => round((microtime(true) - $wallStarted) * 1000, 3),
        'cpuMs' => round(cpuMs() - $cpuStarted, 3),
        'correctlyIdle' => $events === 0,
    ];
}

function measureWakeup(array $state, int $active, int $waves): array
{
    $wallStarted = microtime(true);
    $cpuStarted = cpuMs();
    $activationMs = 0.0;
    $dispatchMs = 0.0;
    $waitMs = 0.0;
    $waitCalls = 0;
    $readinessEvents = 0;
    $emptyWaits = 0;
    $bytesRead = 0;
    $checksum = 0;

    for ($wave = 0; $wave < $waves; $wave++) {
        $payload = chr(65 + ($wave % 26));
        $writeStarted = microtime(true);
        for ($i = 0; $i < $active; $i++) {
            $written = @fwrite($state['connections'][$i]['client'], $payload);
            if ($written !== 1) {
                throw new RuntimeException('activation write failed at wave ' . $wave . ', connection ' . $i);
            }
        }
        $activationMs += (microtime(true) - $writeStarted) * 1000;

        $dispatchStarted = microtime(true);
        $remaining = $active;
        $consumed = [];
        $guard = 0;
        while ($remaining > 0) {
            if (++$guard > max(100, $active * 20)) {
                throw new RuntimeException('wakeup dispatch guard exceeded with ' . $remaining . ' messages missing');
            }
            $waitStarted = microtime(true);
            if ($state['variant'] === 'stream-select') {
                $read = $state['sockets'];
                $write = null;
                $except = null;
                $readyCount = @stream_select($read, $write, $except, 0, 10000);
                if ($readyCount === false) {
                    throw new RuntimeException(selectFailureMessage());
                }
                $waitMs += (microtime(true) - $waitStarted) * 1000;
                $waitCalls++;
                $readinessEvents += $readyCount;
                if ($readyCount === 0) {
                    $emptyWaits++;
                    continue;
                }
                foreach ($read as $socket) {
                    $index = $state['indexByResource'][(int) $socket] ?? null;
                    if ($index === null || isset($consumed[$index]) || $index >= $active) {
                        continue;
                    }
                    $byte = fread($socket, 1);
                    if (is_string($byte) && strlen($byte) === 1) {
                        $consumed[$index] = true;
                        $remaining--;
                        $bytesRead++;
                        $checksum += ord($byte);
                    }
                }
            } else {
                $events = $state['context']->wait(durationFromMicroseconds(10000));
                $waitMs += (microtime(true) - $waitStarted) * 1000;
                $waitCalls++;
                $readinessEvents += count($events);
                if ($events === []) {
                    $emptyWaits++;
                    continue;
                }
                foreach ($events as $watcher) {
                    $index = $watcher->getData();
                    if (!is_int($index) || isset($consumed[$index]) || $index >= $active) {
                        continue;
                    }
                    $byte = fread($state['connections'][$index]['server'], 1);
                    if (is_string($byte) && strlen($byte) === 1) {
                        $consumed[$index] = true;
                        $remaining--;
                        $bytesRead++;
                        $checksum += ord($byte);
                    }
                }
            }
        }
        $dispatchMs += (microtime(true) - $dispatchStarted) * 1000;
    }

    return [
        'activePerWave' => $active,
        'waves' => $waves,
        'waitCalls' => $waitCalls,
        'readinessEvents' => $readinessEvents,
        'emptyWaits' => $emptyWaits,
        'bytesRead' => $bytesRead,
        'checksum' => $checksum,
        'activationMs' => round($activationMs, 3),
        'dispatchMs' => round($dispatchMs, 3),
        'waitMs' => round($waitMs, 3),
        'wallMs' => round((microtime(true) - $wallStarted) * 1000, 3),
        'cpuMs' => round(cpuMs() - $cpuStarted, 3),
    ];
}

function measureChurn(array $state, int $count, int $rounds): array
{
    $wallStarted = microtime(true);
    $cpuStarted = cpuMs();
    $removeMs = 0.0;
    $addMs = 0.0;
    for ($round = 0; $round < $rounds; $round++) {
        $offset = ($round * $count) % count($state['connections']);
        $indexes = [];
        for ($i = 0; $i < $count; $i++) {
            $indexes[] = ($offset + $i) % count($state['connections']);
        }

        $started = microtime(true);
        if ($state['variant'] === 'stream-select') {
            foreach ($indexes as $index) {
                unset($state['sockets'][$index]);
            }
        } else {
            foreach ($indexes as $index) {
                $state['watchers'][$index]->remove();
            }
        }
        $removeMs += (microtime(true) - $started) * 1000;

        $started = microtime(true);
        if ($state['variant'] === 'stream-select') {
            foreach ($indexes as $index) {
                $state['sockets'][$index] = $state['connections'][$index]['server'];
            }
        } else {
            foreach ($indexes as $index) {
                $state['watchers'][$index] = $state['context']->add(
                    new \StreamPollHandle($state['connections'][$index]['server']),
                    [\Io\Poll\Event::Read],
                    $index,
                );
            }
        }
        $addMs += (microtime(true) - $started) * 1000;
    }

    return [
        'rounds' => $rounds,
        'watchersPerRound' => $count,
        'operations' => $rounds * $count,
        'removeMs' => round($removeMs, 3),
        'addMs' => round($addMs, 3),
        'wallMs' => round((microtime(true) - $wallStarted) * 1000, 3),
        'cpuMs' => round(cpuMs() - $cpuStarted, 3),
    ];
}

function durationFromMicroseconds(int $microseconds): \Time\Duration
{
    return \Time\Duration::fromMicroseconds($microseconds);
}

function selectFailureMessage(): string
{
    $error = error_get_last();
    $message = is_array($error) ? (string) ($error['message'] ?? '') : '';
    return $message !== '' ? $message : 'stream_select returned false';
}

function expectedChecksum(int $active, int $waves): int
{
    $sum = 0;
    for ($wave = 0; $wave < $waves; $wave++) {
        $sum += $active * (65 + ($wave % 26));
    }
    return $sum;
}

function cpuMs(): float
{
    $usage = getrusage();
    return (($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000)
        + (($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000);
}

function summarizeSamples(array $samples): array
{
    $grouped = [];
    foreach ($samples as $sample) {
        if (!isset($sample['variant'], $sample['size'])) {
            continue;
        }
        $grouped[$sample['size'] . ':' . $sample['variant']][] = $sample;
    }

    $summary = [];
    foreach ($grouped as $key => $group) {
        [$size, $variant] = explode(':', $key, 2);
        $correct = array_values(array_filter($group, static fn (array $sample): bool => ($sample['correct'] ?? false) === true));
        $failed = array_values(array_filter($group, static fn (array $sample): bool => ($sample['correct'] ?? false) !== true));
        $entry = [
            'size' => (int) $size,
            'variant' => $variant,
            'samples' => count($group),
            'correctSamples' => count($correct),
            'failedSamples' => count($failed),
            'failurePhases' => array_values(array_unique(array_map(static fn (array $sample): string => (string) ($sample['failure']['phase'] ?? 'correctness'), $failed))),
        ];
        foreach (
            [
                'registrationMs' => ['registration', 'wallMs'],
                'connectionDeltaBytes' => ['memory', 'connectionDeltaBytes'],
                'watcherDeltaBytes' => ['memory', 'watcherDeltaBytes'],
                'idleWaitMs' => ['idle', 'waitMs'],
                'idleWallMs' => ['idle', 'wallMs'],
                'idleCpuMs' => ['idle', 'cpuMs'],
                'wakeupActivationMs' => ['wakeup', 'activationMs'],
                'wakeupDispatchMs' => ['wakeup', 'dispatchMs'],
                'wakeupWaitMs' => ['wakeup', 'waitMs'],
                'wakeupWallMs' => ['wakeup', 'wallMs'],
                'wakeupCpuMs' => ['wakeup', 'cpuMs'],
                'churnWallMs' => ['churn', 'wallMs'],
                'churnCpuMs' => ['churn', 'cpuMs'],
                'processCpuMs' => ['process', 'cpuMs'],
                'peakMemoryBytes' => ['process', 'peakMemoryBytes'],
            ] as $name => $path
        ) {
            $values = [];
            foreach ($correct as $sample) {
                $value = $sample[$path[0]][$path[1]] ?? null;
                if (is_numeric($value)) {
                    $values[] = (float) $value;
                }
            }
            if ($values !== []) {
                $entry[$name] = median($values);
            }
        }
        $summary[] = $entry;
    }
    usort($summary, static fn (array $a, array $b): int => [$a['size'], $a['variant']] <=> [$b['size'], $b['variant']]);
    return $summary;
}

function median(array $values): float
{
    sort($values);
    $count = count($values);
    $middle = intdiv($count, 2);
    if ($count % 2 === 1) {
        return round($values[$middle], 3);
    }
    return round(($values[$middle - 1] + $values[$middle]) / 2, 3);
}
