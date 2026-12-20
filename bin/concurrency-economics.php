<?php

declare(strict_types=1);

/**
 * Phase-B concurrency economics probe.
 *
 * The probe integrates watcher cardinality, activity density and watched
 * connection lifetime in one exact-work loopback workload. It remains below
 * the HTTP/framework layer: structural counters and correctness are primary,
 * while timings are local supporting evidence.
 */

$options = getopt('', [
    'sizes::',
    'activity-denominators::',
    'lifetimes::',
    'cycles::',
    'idle-waits::',
    'repetitions::',
    'timeout-us::',
    'dispatch-timeout-us::',
    'out::',
    'sample',
    'variant::',
    'size::',
    'activity-denominator::',
    'lifetime::',
    'repetition::',
    'variants::',
]);

if (isset($options['sample'])) {
    $sample = runSample(
        (string) opt($options, 'variant', 'stream-select'),
        (int) opt($options, 'size', 64),
        (int) opt($options, 'activity-denominator', 16),
        (int) opt($options, 'lifetime', 16),
        (int) opt($options, 'cycles', 4),
        (int) opt($options, 'idle-waits', 1),
        (int) opt($options, 'timeout-us', 0),
        (int) opt($options, 'dispatch-timeout-us', 10000),
        (int) opt($options, 'repetition', 0),
    );
    echo json_encode($sample, JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

$sizes = parseIntList((string) opt($options, 'sizes', '64,256,448,1024'));
$activityDenominators = parseIntList((string) opt($options, 'activity-denominators', '16,4,1'));
$lifetimes = parseIntList((string) opt($options, 'lifetimes', '64,8,1'));
$cycles = (int) opt($options, 'cycles', 16);
$idleWaits = (int) opt($options, 'idle-waits', 2);
$repetitions = (int) opt($options, 'repetitions', 3);
$timeoutUs = (int) opt($options, 'timeout-us', 0);
$dispatchTimeoutUs = (int) opt($options, 'dispatch-timeout-us', 10000);
$out = (string) opt($options, 'out', 'benchmarks/results/concurrency-economics.json');
$variants = parseStringList((string) opt($options, 'variants', 'stream-select,io-poll-poll,io-poll-epoll'));

if ($cycles < 1 || $idleWaits < 0 || $repetitions < 1) {
    throw new InvalidArgumentException('cycles and repetitions must be positive; idle waits cannot be negative');
}
foreach (array_merge($sizes, $activityDenominators, $lifetimes) as $value) {
    if ($value < 1) {
        throw new InvalidArgumentException('sizes, activity denominators and lifetimes must be positive');
    }
}
foreach ($variants as $variantName) {
    if (!in_array($variantName, ['stream-select', 'io-poll-poll', 'io-poll-epoll'], true)) {
        throw new InvalidArgumentException('unknown variant: ' . $variantName);
    }
}

$samples = [];
$executionIndex = 0;
$started = microtime(true);
for ($repetition = 0; $repetition < $repetitions; $repetition++) {
    $orderedVariants = [];
    for ($i = 0; $i < count($variants); $i++) {
        $orderedVariants[] = $variants[($i + $repetition) % count($variants)];
    }
    foreach ($sizes as $size) {
        foreach ($activityDenominators as $activityDenominator) {
            foreach ($lifetimes as $lifetime) {
                foreach ($orderedVariants as $variant) {
                    $sample = runChildSample(
                        $variant,
                        $size,
                        $activityDenominator,
                        $lifetime,
                        $cycles,
                        $idleWaits,
                        $timeoutUs,
                        $dispatchTimeoutUs,
                        $repetition,
                    );
                    $sample['executionIndex'] = $executionIndex++;
                    $samples[] = $sample;
                }
            }
        }
    }
}

$artifact = [
    'suite' => 'concurrency-economics',
    'phase' => 'phase-b-concurrency-economics',
    'generatedAt' => gmdate('c'),
    'environment' => environmentFacts(),
    'configuration' => [
        'sizes' => $sizes,
        'activityDenominators' => $activityDenominators,
        'lifetimes' => $lifetimes,
        'cycles' => $cycles,
        'idleWaitsPerCycle' => $idleWaits,
        'repetitions' => $repetitions,
        'idleTimeoutUs' => $timeoutUs,
        'dispatchTimeoutUs' => $dispatchTimeoutUs,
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
        throw new InvalidArgumentException('at least one integer item is required');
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

function runChildSample(string $variant, int $size, int $activityDenominator, int $lifetime, int $cycles, int $idleWaits, int $timeoutUs, int $dispatchTimeoutUs, int $repetition): array
{
    $command = [
        PHP_BINARY,
        __FILE__,
        '--sample',
        '--variant=' . $variant,
        '--size=' . $size,
        '--activity-denominator=' . $activityDenominator,
        '--lifetime=' . $lifetime,
        '--cycles=' . $cycles,
        '--idle-waits=' . $idleWaits,
        '--timeout-us=' . $timeoutUs,
        '--dispatch-timeout-us=' . $dispatchTimeoutUs,
        '--repetition=' . $repetition,
    ];
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        return processFailure($variant, $size, $activityDenominator, $lifetime, $repetition, 'unable to start child process');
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
            $activityDenominator,
            $lifetime,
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

function processFailure(string $variant, int $size, int $activityDenominator, int $lifetime, int $repetition, string $message, array $extra = []): array
{
    return [
        'variant' => $variant,
        'size' => $size,
        'activityDenominator' => $activityDenominator,
        'lifetime' => $lifetime,
        'repetition' => $repetition,
        'correct' => false,
        'failure' => ['phase' => 'process', 'message' => $message, 'extra' => $extra],
    ];
}

function runSample(string $variant, int $size, int $activityDenominator, int $lifetime, int $cycles, int $idleWaits, int $timeoutUs, int $dispatchTimeoutUs, int $repetition): array
{
    $active = max(1, intdiv($size + $activityDenominator - 1, $activityDenominator));
    $sample = [
        'variant' => $variant,
        'size' => $size,
        'activityDenominator' => $activityDenominator,
        'activityPerCycle' => $active,
        'lifetime' => $lifetime,
        'repetition' => $repetition,
        'correct' => false,
        'failure' => null,
    ];
    $connections = [];
    $listener = null;
    $state = null;
    $phase = 'setup';
    $wallStarted = microtime(true);
    $cpuStarted = cpuMs();
    $memoryAtProcessStart = memory_get_usage();

    try {
        [$connections, $listener, $listenerAddress, $setupMs] = createConnectionPool($size);
        $sample['setup'] = [
            'connections' => count($connections),
            'wallMs' => round($setupMs, 3),
        ];

        $phase = 'registration';
        $memoryBefore = memory_get_usage();
        $registrationStarted = microtime(true);
        $registrationCpuStarted = cpuMs();
        $state = registerWatchers($variant, $connections);
        $state['listener'] = $listener;
        $state['listenerAddress'] = $listenerAddress;
        $registrationMs = (microtime(true) - $registrationStarted) * 1000;
        $registrationCpuMs = cpuMs() - $registrationCpuStarted;
        $memoryAfter = memory_get_usage();
        $sample['registration'] = [
            'wallMs' => round($registrationMs, 3),
            'cpuMs' => round($registrationCpuMs, 3),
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

        $phase = 'workload';
        $sample['workload'] = measureEconomicsWorkload($state, $active, $cycles, $idleWaits, $timeoutUs, $dispatchTimeoutUs, $lifetime);

        $phase = 'verification';
        $expectedBytes = $active * $cycles;
        $expectedChecksum = expectedChecksum($active, $cycles);
        $expectedReplacements = expectedReplacementCount($size, $lifetime, $cycles);
        $sample['verification'] = [
            'expectedBytes' => $expectedBytes,
            'actualBytes' => $sample['workload']['bytesRead'] ?? 0,
            'expectedChecksum' => $expectedChecksum,
            'actualChecksum' => $sample['workload']['checksum'] ?? 0,
            'expectedReplacements' => $expectedReplacements,
            'actualReplacements' => $sample['workload']['replacements'] ?? -1,
            'bytesMatch' => ($sample['workload']['bytesRead'] ?? 0) === $expectedBytes,
            'checksumMatch' => ($sample['workload']['checksum'] ?? 0) === $expectedChecksum,
            'replacementsMatch' => ($sample['workload']['replacements'] ?? -1) === $expectedReplacements,
            'idleWasEmpty' => ($sample['workload']['idleEvents'] ?? -1) === 0,
        ];
        $sample['correct'] = $sample['verification']['bytesMatch']
            && $sample['verification']['checksumMatch']
            && $sample['verification']['replacementsMatch']
            && $sample['verification']['idleWasEmpty'];
    } catch (Throwable $e) {
        $sample['failure'] = [
            'phase' => $phase,
            'type' => $e::class,
            'message' => $e->getMessage(),
        ];
        $sample['correct'] = false;
    } finally {
        $cleanupStarted = microtime(true);
        $cleanupConnections = is_array($state) && isset($state['connections']) && is_array($state['connections']) ? $state['connections'] : $connections;
        foreach ($cleanupConnections as $pair) {
            if (is_resource($pair['client'])) {
                fclose($pair['client']);
            }
            if (is_resource($pair['server'])) {
                fclose($pair['server']);
            }
        }
        if (is_resource($listener)) {
            fclose($listener);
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

/** @return array{0:list<array{client:mixed,server:mixed}>,1:mixed,2:string,3:float} */
function createConnectionPool(int $count): array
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
            $connections[] = createConnectionPair($listener, $address, $i);
        }
    } catch (Throwable $e) {
        foreach ($connections as $pair) {
            fclose($pair['client']);
            fclose($pair['server']);
        }
        fclose($listener);
        throw $e;
    }

    return [$connections, $listener, $address, (microtime(true) - $started) * 1000];
}

/** @return array{client:mixed,server:mixed} */
function createConnectionPair(mixed $listener, string $address, int $index): array
{
    $client = @stream_socket_client($address, $clientErrno, $clientErrstr, 1.0);
    if (!is_resource($client)) {
        throw new RuntimeException('client connect failed at ' . $index . ': ' . $clientErrstr . ' (' . $clientErrno . ')');
    }
    $server = @stream_socket_accept($listener, 1.0);
    if (!is_resource($server)) {
        fclose($client);
        throw new RuntimeException('accept failed at connection ' . $index);
    }
    stream_set_blocking($client, false);
    stream_set_blocking($server, false);
    return ['client' => $client, 'server' => $server];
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

function measureEconomicsWorkload(array &$state, int $active, int $cycles, int $idleWaits, int $timeoutUs, int $dispatchTimeoutUs, int $lifetime): array
{
    $wallStarted = microtime(true);
    $cpuStarted = cpuMs();
    $size = count($state['connections']);
    $ages = [];
    for ($index = 0; $index < $size; $index++) {
        $ages[$index] = $index % $lifetime;
    }

    $idleWallMs = $idleCpuMs = 0.0;
    $activationWallMs = $activationCpuMs = 0.0;
    $dispatchWallMs = $dispatchCpuMs = 0.0;
    $churnWallMs = $churnCpuMs = 0.0;
    $socketChurnMs = $watcherRemoveMs = $watcherAddMs = 0.0;
    $socketChurnCpuMs = $watcherRemoveCpuMs = $watcherAddCpuMs = 0.0;
    $idleWaitCalls = $idleEvents = $idleTimeouts = 0;
    $dispatchWaitCalls = $readinessEvents = $emptyWaits = 0;
    $bytesRead = $checksum = $replacements = 0;

    for ($cycle = 0; $cycle < $cycles; $cycle++) {
        $phaseWall = microtime(true);
        $phaseCpu = cpuMs();
        for ($idle = 0; $idle < $idleWaits; $idle++) {
            $ready = waitReadyIndexes($state, $timeoutUs);
            $idleWaitCalls++;
            $idleEvents += count($ready);
            if ($ready === []) {
                $idleTimeouts++;
            }
        }
        $idleWallMs += (microtime(true) - $phaseWall) * 1000;
        $idleCpuMs += cpuMs() - $phaseCpu;

        $activeIndexes = [];
        $activeMap = [];
        $offset = ($cycle * $active) % $size;
        for ($i = 0; $i < $active; $i++) {
            $index = ($offset + $i) % $size;
            $activeIndexes[] = $index;
            $activeMap[$index] = true;
        }

        $phaseWall = microtime(true);
        $phaseCpu = cpuMs();
        $payload = chr(65 + ($cycle % 26));
        foreach ($activeIndexes as $index) {
            $written = @fwrite($state['connections'][$index]['client'], $payload);
            if ($written !== 1) {
                throw new RuntimeException('activation write failed at cycle ' . $cycle . ', connection ' . $index);
            }
        }
        $activationWallMs += (microtime(true) - $phaseWall) * 1000;
        $activationCpuMs += cpuMs() - $phaseCpu;

        $phaseWall = microtime(true);
        $phaseCpu = cpuMs();
        $remaining = $active;
        $consumed = [];
        $guard = 0;
        while ($remaining > 0) {
            if (++$guard > max(100, $active * 20)) {
                throw new RuntimeException('dispatch guard exceeded at cycle ' . $cycle . ' with ' . $remaining . ' messages missing');
            }
            $ready = waitReadyIndexes($state, $dispatchTimeoutUs);
            $dispatchWaitCalls++;
            $readinessEvents += count($ready);
            if ($ready === []) {
                $emptyWaits++;
                continue;
            }
            foreach ($ready as $index) {
                if (!isset($activeMap[$index]) || isset($consumed[$index])) {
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
        $dispatchWallMs += (microtime(true) - $phaseWall) * 1000;
        $dispatchCpuMs += cpuMs() - $phaseCpu;

        $phaseWall = microtime(true);
        $phaseCpu = cpuMs();
        $expired = [];
        for ($index = 0; $index < $size; $index++) {
            $ages[$index]++;
            if ($ages[$index] >= $lifetime) {
                $expired[] = $index;
                $ages[$index] = 0;
            }
        }
        if ($expired !== []) {
            $replacements += count($expired);

            $operationWall = microtime(true);
            $operationCpu = cpuMs();
            removeExpiredWatchers($state, $expired);
            $watcherRemoveMs += (microtime(true) - $operationWall) * 1000;
            $watcherRemoveCpuMs += cpuMs() - $operationCpu;

            $operationWall = microtime(true);
            $operationCpu = cpuMs();
            recreateExpiredConnections($state, $expired);
            $socketChurnMs += (microtime(true) - $operationWall) * 1000;
            $socketChurnCpuMs += cpuMs() - $operationCpu;

            $operationWall = microtime(true);
            $operationCpu = cpuMs();
            addReplacementWatchers($state, $expired);
            $watcherAddMs += (microtime(true) - $operationWall) * 1000;
            $watcherAddCpuMs += cpuMs() - $operationCpu;
        }
        $churnWallMs += (microtime(true) - $phaseWall) * 1000;
        $churnCpuMs += cpuMs() - $phaseCpu;
    }

    return [
        'cycles' => $cycles,
        'activePerCycle' => $active,
        'lifetime' => $lifetime,
        'idleWaitsPerCycle' => $idleWaits,
        'idleWaitCalls' => $idleWaitCalls,
        'idleEvents' => $idleEvents,
        'idleTimeouts' => $idleTimeouts,
        'dispatchWaitCalls' => $dispatchWaitCalls,
        'readinessEvents' => $readinessEvents,
        'emptyWaits' => $emptyWaits,
        'bytesRead' => $bytesRead,
        'checksum' => $checksum,
        'replacements' => $replacements,
        'idleWallMs' => round($idleWallMs, 3),
        'idleCpuMs' => round($idleCpuMs, 3),
        'activationWallMs' => round($activationWallMs, 3),
        'activationCpuMs' => round($activationCpuMs, 3),
        'dispatchWallMs' => round($dispatchWallMs, 3),
        'dispatchCpuMs' => round($dispatchCpuMs, 3),
        'churnWallMs' => round($churnWallMs, 3),
        'churnCpuMs' => round($churnCpuMs, 3),
        'socketChurnMs' => round($socketChurnMs, 3),
        'watcherRemoveMs' => round($watcherRemoveMs, 3),
        'watcherAddMs' => round($watcherAddMs, 3),
        'socketChurnCpuMs' => round($socketChurnCpuMs, 3),
        'watcherRemoveCpuMs' => round($watcherRemoveCpuMs, 3),
        'watcherAddCpuMs' => round($watcherAddCpuMs, 3),
        'wallMs' => round((microtime(true) - $wallStarted) * 1000, 3),
        'cpuMs' => round(cpuMs() - $cpuStarted, 3),
    ];
}

/** @return list<int> */
function waitReadyIndexes(array $state, int $timeoutUs): array
{
    if ($state['variant'] === 'stream-select') {
        $read = $state['sockets'];
        $write = null;
        $except = null;
        $readyCount = @stream_select($read, $write, $except, 0, $timeoutUs);
        if ($readyCount === false) {
            throw new RuntimeException(selectFailureMessage());
        }
        if ($readyCount === 0) {
            return [];
        }
        $indexes = [];
        foreach ($read as $socket) {
            $index = $state['indexByResource'][(int) $socket] ?? null;
            if (is_int($index)) {
                $indexes[] = $index;
            }
        }
        return $indexes;
    }

    $events = $state['context']->wait(durationFromMicroseconds($timeoutUs));
    $indexes = [];
    foreach ($events as $watcher) {
        $index = $watcher->getData();
        if (is_int($index)) {
            $indexes[] = $index;
        }
    }
    return $indexes;
}

/** @param list<int> $indexes */
function removeExpiredWatchers(array &$state, array $indexes): void
{
    foreach ($indexes as $index) {
        $oldPair = $state['connections'][$index];
        if ($state['variant'] === 'stream-select') {
            unset($state['sockets'][$index], $state['indexByResource'][(int) $oldPair['server']]);
        } else {
            $state['watchers'][$index]->remove();
            unset($state['watchers'][$index]);
        }
    }
}

/** @param list<int> $indexes */
function recreateExpiredConnections(array &$state, array $indexes): void
{
    foreach ($indexes as $index) {
        $oldPair = $state['connections'][$index];
        fclose($oldPair['client']);
        fclose($oldPair['server']);
    }
    foreach ($indexes as $index) {
        $state['connections'][$index] = createConnectionPair($state['listener'], $state['listenerAddress'], $index);
    }
}

/** @param list<int> $indexes */
function addReplacementWatchers(array &$state, array $indexes): void
{
    foreach ($indexes as $index) {
        $server = $state['connections'][$index]['server'];
        if ($state['variant'] === 'stream-select') {
            $state['sockets'][$index] = $server;
            $state['indexByResource'][(int) $server] = $index;
        } else {
            $state['watchers'][$index] = $state['context']->add(
                new \StreamPollHandle($server),
                [\Io\Poll\Event::Read],
                $index,
            );
        }
    }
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

function expectedChecksum(int $active, int $cycles): int
{
    $sum = 0;
    for ($cycle = 0; $cycle < $cycles; $cycle++) {
        $sum += $active * (65 + ($cycle % 26));
    }
    return $sum;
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
        if (!isset($sample['variant'], $sample['size'], $sample['activityDenominator'], $sample['lifetime'])) {
            continue;
        }
        $key = $sample['size'] . ':' . $sample['activityDenominator'] . ':' . $sample['lifetime'] . ':' . $sample['variant'];
        $grouped[$key][] = $sample;
    }

    $summary = [];
    foreach ($grouped as $key => $group) {
        [$size, $activityDenominator, $lifetime, $variant] = explode(':', $key, 4);
        $correct = array_values(array_filter($group, static fn (array $sample): bool => ($sample['correct'] ?? false) === true));
        $failed = array_values(array_filter($group, static fn (array $sample): bool => ($sample['correct'] ?? false) !== true));
        $entry = [
            'size' => (int) $size,
            'activityDenominator' => (int) $activityDenominator,
            'lifetime' => (int) $lifetime,
            'variant' => $variant,
            'samples' => count($group),
            'correctSamples' => count($correct),
            'failedSamples' => count($failed),
            'failurePhases' => array_values(array_unique(array_map(static fn (array $sample): string => (string) ($sample['failure']['phase'] ?? 'correctness'), $failed))),
        ];
        foreach (
            [
                'registrationMs' => ['registration', 'wallMs'],
                'registrationCpuMs' => ['registration', 'cpuMs'],
                'watcherDeltaBytes' => ['memory', 'watcherDeltaBytes'],
                'bytesRead' => ['workload', 'bytesRead'],
                'readinessEvents' => ['workload', 'readinessEvents'],
                'replacements' => ['workload', 'replacements'],
                'idleWaitCalls' => ['workload', 'idleWaitCalls'],
                'dispatchWaitCalls' => ['workload', 'dispatchWaitCalls'],
                'workloadWallMs' => ['workload', 'wallMs'],
                'workloadCpuMs' => ['workload', 'cpuMs'],
                'idleWallMs' => ['workload', 'idleWallMs'],
                'idleCpuMs' => ['workload', 'idleCpuMs'],
                'activationWallMs' => ['workload', 'activationWallMs'],
                'activationCpuMs' => ['workload', 'activationCpuMs'],
                'dispatchWallMs' => ['workload', 'dispatchWallMs'],
                'dispatchCpuMs' => ['workload', 'dispatchCpuMs'],
                'churnWallMs' => ['workload', 'churnWallMs'],
                'churnCpuMs' => ['workload', 'churnCpuMs'],
                'socketChurnMs' => ['workload', 'socketChurnMs'],
                'watcherRemoveMs' => ['workload', 'watcherRemoveMs'],
                'watcherAddMs' => ['workload', 'watcherAddMs'],
                'socketChurnCpuMs' => ['workload', 'socketChurnCpuMs'],
                'watcherRemoveCpuMs' => ['workload', 'watcherRemoveCpuMs'],
                'watcherAddCpuMs' => ['workload', 'watcherAddCpuMs'],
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
    usort($summary, static fn (array $a, array $b): int => [$a['size'], $a['activityDenominator'], $a['lifetime'], $a['variant']] <=> [$b['size'], $b['activityDenominator'], $b['lifetime'], $b['variant']]);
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
