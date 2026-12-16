<?php

declare(strict_types=1);

use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\QueryCost\Q0EfficientOrderHistory;
use HeavyWorld\QueryCost\Q1NPlusOneOrderHistory;
use HeavyWorld\QueryCost\Q4BatchedOrderHistory;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;
use Kaly\Db\Database;
use Kaly\Db\QueryRecorder;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['scale::', 'reps::', 'out::']);
$scale = max(5, (int) ($options['scale'] ?? 50));
$reps = max(1, (int) ($options['reps'] ?? 3));
$out = (string) ($options['out'] ?? 'benchmarks/results/infra-sensitivity.json');
$started = microtime(true);

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';

// Parse the effective Heavy World DSN. Only loopback PostgreSQL topologies are
// supported: the proxy forwards to a fixed loopback target and anything else
// would silently measure the wrong path, so refuse it explicitly.
if (!preg_match('/^pgsql:host=([^;]+);port=(\d+);dbname=([^;]+)/', $dsn, $m)) {
    fwrite(STDERR, 'unsupported DSN shape for infra-sensitivity: ' . $dsn . PHP_EOL);
    exit(2);
}
[, $dsnHost, $dsnPort, $dsnDb] = [$m[0], $m[1], (int) $m[2], $m[3]];
if (!in_array($dsnHost, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, 'infra-sensitivity requires a loopback PostgreSQL host, got: ' . $dsnHost . PHP_EOL);
    exit(2);
}

$schemaName = 'is_' . bin2hex(random_bytes(4));
$recorder = new TransactionTaxRecorder();
$schema = TransactionCostSchema::create($schemaName, $recorder);

// Nominal one-way delay levels of the proxy, in milliseconds. The baseline is
// a direct connection. What matters for interpretation is the MEASURED
// per-operation duration per level — nominal values are only the mechanism
// input.
$nominalLevels = [0.0, 0.5, 1.0, 2.0, 5.0];

$artifact = [
    'suite' => 'infra-sensitivity',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'php' => PHP_VERSION,
        'postgresql' => (new PDO($dsn, $user, $password))->query('SHOW server_version')->fetchColumn(),
        'kalyDb' => Composer\InstalledVersions::getVersion('lekoala/kaly-db'),
    ],
    'protocol' => [
        'scale' => $scale,
        'reps' => $reps,
        'target' => $dsnHost . ':' . $dsnPort . '/' . $dsnDb,
        'variants' => 'P2 variants reused unchanged: q0 constant-count, q1 N+1, q4 batched chunks of 25',
        'mechanism' => 'experiment-local PHP stream_select TCP proxy delaying each network flight by the nominal one-way latency; microsecond-resolution event loop, reads never blocked behind sleeps, bursts pipeline per flight, partial writes re-queued; no host-wide network settings',
        'operationCostMeasurement' => 'median duration of a single PDO operation repeated 30 times per protocol shape before each benchmark group — these are PDO operation durations, not network RTTs and not PostgreSQL protocol exchange counts',
        'protocolChunks' => 'client+server TCP chunks relayed per workload connection, attribution by strict sequential connection ordering with per-connection lifecycle release; approximate protocol evidence only, TCP segmentation does not map exactly to PostgreSQL messages',
    ],
];

$waitLines = static function (string $file, int $count, float $timeoutS = 3.0): bool {
    $deadline = microtime(true) + $timeoutS;
    do {
        $lines = is_file($file) ? count(file($file) ?: []) : 0;
        if ($lines >= $count) {
            return true;
        }
        usleep(30000);
    } while (microtime(true) < $deadline);
    return false;
};

try {
    // Fixture construction through the real services on the direct connection.
    $services = $schema->services('t1');
    (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed(WorldProfile::small());
    $customerId = $services['customers']->register('latency@example.com', 'Latency Probe');
    for ($i = 0; $i < $scale; $i++) {
        $orderId = $services['orders']->placeOrder('IS-' . $i, $customerId, [
            ['productId' => 1 + ($i % 4), 'warehouseId' => 1, 'quantity' => 1],
        ]);
        if ($i % 3 === 0) {
            $services['orders']->confirmPayment($orderId);
        }
    }
    $artifact['fixture'] = ['scaleCustomer' => $customerId];

    // One workload repetition inside a scope that owns every reference to the
    // connection: when the closure returns, PDO, Database, recorder and variant
    // instances are all released and the connection actually closes.
    $runWorkload = static function (int $port, string $variant) use ($user, $password, $customerId, $schemaName, $dsnDb): array {
        $pdo = new PDO('pgsql:host=127.0.0.1;port=' . $port . ';dbname=' . $dsnDb, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('SET search_path TO ' . $schemaName);
        $queryRecorder = new QueryRecorder();
        $db = new Database($pdo, observer: $queryRecorder->record(...), parameterFingerprints: true);
        $instance = match ($variant) {
            'q0' => new Q0EfficientOrderHistory($db),
            'q1' => new Q1NPlusOneOrderHistory($db),
            default => new Q4BatchedOrderHistory($db),
        };
        $t = microtime(true);
        $report = $queryRecorder->capture(static function () use ($instance, $customerId): void {
            $instance->history($customerId);
        });
        $wall = (microtime(true) - $t) * 1000;
        return ['wallMs' => $wall, 'queryCount' => $report->queryCount()];
    };

    $measureEndpoint = static function (int $port, ?string $statsFile) use ($user, $password, $reps, $runWorkload, $waitLines, $dsnDb): array {
        $dsnP = 'pgsql:host=127.0.0.1;port=' . $port . ';dbname=' . $dsnDb;

        // Per-operation PDO cost characterization before the benchmark group —
        // operation durations, not network RTTs.
        $probe = new PDO($dsnP, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $simple = [];
        for ($i = 0; $i < 30; $i++) {
            $t = microtime(true);
            $probe->query('SELECT 1');
            $simple[] = (microtime(true) - $t) * 1000;
        }
        $prepared = [];
        for ($i = 0; $i < 30; $i++) {
            $t = microtime(true);
            $st = $probe->prepare('SELECT 1 WHERE 1 = ?');
            $st->execute([1]);
            $st->fetchAll();
            $prepared[] = (microtime(true) - $t) * 1000;
        }
        $reused = [];
        $st2 = $probe->prepare('SELECT 1 WHERE 1 = ?');
        for ($i = 0; $i < 30; $i++) {
            $t = microtime(true);
            $st2->execute([1]);
            $st2->fetchAll();
            $reused[] = (microtime(true) - $t) * 1000;
        }
        // Every statement reference must be released: a PDOStatement keeps the
        // connection alive, which would defer its close (and its accumulated
        // chunk statistics) past the workload measurements.
        $st = null;
        $st2 = null;
        $probe = null;
        sort($simple);
        sort($prepared);
        sort($reused);
        $operationCost = [
            'pdoSimpleMedianMs' => round($simple[15], 4),
            'pdoFreshPrepareMedianMs' => round($prepared[15], 4),
            'pdoReusedPrepareMedianMs' => round($reused[15], 4),
            'note' => 'duration of one PDO operation in each protocol shape; not a network RTT and not a protocol exchange count',
        ];

        $readTotals = static function (string $file): array {
            $series = [];
            if (is_file($file)) {
                foreach (file($file) ?: [] as $line) {
                    $snap = json_decode((string) $line, true);
                    if (is_array($snap)) {
                        $series[] = (int) ($snap['clientToServer'] ?? 0) + (int) ($snap['serverToClient'] ?? 0);
                    }
                }
            }
            return $series;
        };

        // Protocol cost of connection setup alone: one empty connection, its
        // lifecycle fully released before reading the stats.
        $emptyChunks = null;
        if ($statsFile !== null) {
            // The probe connection is closed above; its stats line must land
            // first so it is never attributed to a workload connection.
            $preLines = is_file($statsFile) ? count(file($statsFile) ?: []) : 0;
            if (!$waitLines($statsFile, $preLines + 1)) {
                throw new RuntimeException('probe-connection chunk statistics never landed; network-counter attribution is a validity condition of this experiment');
            }
            $baseTotals = $readTotals($statsFile);
            (static function () use ($dsnP, $user, $password): void {
                $c = new PDO($dsnP, $user, $password);
            })();
            if (!$waitLines($statsFile, count($baseTotals) + 1)) {
                throw new RuntimeException('empty-connection chunk statistics never landed; network-counter attribution is a validity condition of this experiment');
            }
            $totals = $readTotals($statsFile);
            $emptyChunks = end($totals) - (end($baseTotals) ?: 0);
        }

        $workloads = [];
        foreach (['q0', 'q1', 'q4'] as $variant) {
            $wall = [];
            $queryCounts = [];
            $chunks = [];
            for ($rep = 0; $rep < $reps; $rep++) {
                $baseTotals = $statsFile !== null ? $readTotals($statsFile) : [];
                $result = $runWorkload($port, $variant);
                $wall[] = $result['wallMs'];
                $queryCounts[] = $result['queryCount'];
                if ($statsFile !== null) {
                    if (!$waitLines($statsFile, count($baseTotals) + 1)) {
                        throw new RuntimeException('workload chunk statistics never landed for ' . $variant . ' rep ' . $rep . '; network-counter attribution is a validity condition of this experiment');
                    }
                    $totals = $readTotals($statsFile);
                    $chunks[] = end($totals) - (end($baseTotals) ?: 0);
                }
            }
            sort($wall);
            sort($chunks);
            $workloads[$variant] = [
                'wallMedianMs' => round($wall[(int) (($reps - 1) / 2)], 3),
                'wallMinMs' => round($wall[0], 3),
                'wallMaxMs' => round($wall[$reps - 1], 3),
                'wallAllMs' => array_map(static fn (float $v): float => round($v, 3), $wall),
                'queryCount' => $queryCounts[0],
                'proxyChunksPerConnection' => $chunks,
                'chunkMeasurementsComplete' => $statsFile === null || count($chunks) === $reps,
                'proxyChunksMedian' => $chunks === [] ? null : $chunks[(int) ((count($chunks) - 1) / 2)],
            ];
        }
        return ['operationCost' => $operationCost, 'emptyConnectionChunks' => $emptyChunks, 'workloads' => $workloads];
    };

    $levels = [];

    // Baseline: direct connection, no proxy.
    $levels[] = ['label' => 'baseline-direct', 'nominalOneWayMs' => null] + $measureEndpoint($dsnPort, null);

    // Mechanism validation: raw echo server + echo-targeted proxy at the mid
    // level. A correct proxy adds exactly 2 x nominal one-way delay to a
    // single request/response exchange. This validates the mechanism itself,
    // independent of PostgreSQL protocol behavior.
    $proxyBin = dirname(__DIR__) . '/benchmarks/infra/latency-proxy.php';
    $echoBin = dirname(__DIR__) . '/benchmarks/infra/echo-probe.php';
    // Dynamic ports and a unique stats file, same isolation discipline as P2:
    // fixed ports and shared paths would collide with a concurrent experiment.
    $echoServerSocket = stream_socket_server('tcp://127.0.0.1:0');
    $echoProxySocket = stream_socket_server('tcp://127.0.0.1:0');
    if ($echoServerSocket === false || $echoProxySocket === false) {
        throw new RuntimeException('failed to reserve echo probe ports');
    }
    $echoPort = (int) explode(':', (string) stream_socket_get_name($echoServerSocket, false))[1];
    $echoProxyPort = (int) explode(':', (string) stream_socket_get_name($echoProxySocket, false))[1];
    fclose($echoServerSocket);
    fclose($echoProxySocket);
    $echoStats = sys_get_temp_dir() . '/echo-stats-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '.jsonl';
    $echoServer = proc_open('exec ' . PHP_BINARY . ' ' . escapeshellarg($echoBin) . ' server ' . $echoPort . ' >/dev/null 2>&1', [], $p1);
    $echoProxy = proc_open('exec ' . PHP_BINARY . ' ' . escapeshellarg($proxyBin) . ' ' . $echoProxyPort . ' ' . $echoPort . ' 1 ' . escapeshellarg($echoStats) . ' >/dev/null 2>&1', [], $p2);
    usleep(600000);
    if (is_resource($echoServer) && is_resource($echoProxy)) {
        $direct = json_decode((string) shell_exec(PHP_BINARY . ' ' . escapeshellarg($echoBin) . ' client ' . $echoPort), true);
        $proxied = json_decode((string) shell_exec(PHP_BINARY . ' ' . escapeshellarg($echoBin) . ' client ' . $echoProxyPort), true);
        $artifact['mechanismValidation'] = [
            'nominalOneWayMs' => 1.0,
            'echoDirectMedianMs' => is_array($direct) ? $direct['echoMedianMs'] : null,
            'echoProxiedMedianMs' => is_array($proxied) ? $proxied['echoMedianMs'] : null,
            'expectation' => 'proxied echo round trip ≈ direct + 2 × nominal one-way delay',
        ];
    }
    foreach ([$echoServer, $echoProxy] as $proc) {
        if (is_resource($proc)) {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    // Proxied latency levels. The 0 ms level is the control measuring proxy
    // overhead itself.
    foreach ($nominalLevels as $delay) {
        $statsFile = sys_get_temp_dir() . '/is-stats-' . getmypid() . '-' . str_replace('.', '_', (string) $delay) . '.jsonl';
        @unlink($statsFile);
        // Reserve a dynamic port: fixed port ranges collide with concurrent or
        // zombie experiments. The exec prefix makes proc_terminate reach the
        // php process rather than only the sh -c wrapper.
        $reservation = stream_socket_server('tcp://127.0.0.1:0');
        if ($reservation === false) {
            throw new RuntimeException('failed to reserve a proxy port');
        }
        $port = (int) explode(':', (string) stream_socket_get_name($reservation, false))[1];
        fclose($reservation);
        $cmd = 'exec ' . PHP_BINARY . ' ' . escapeshellarg($proxyBin) . ' ' . $port . ' ' . $dsnPort . ' ' . $delay . ' ' . escapeshellarg($statsFile) . ' >/dev/null 2>&1';
        $proc = proc_open($cmd, [], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('failed to start latency proxy');
        }
        usleep(700000);
        try {
            $levels[] = ['label' => 'proxy-' . $delay . 'ms', 'nominalOneWayMs' => $delay] + $measureEndpoint($port, $statsFile);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }
    $artifact['levels'] = $levels;
} finally {
    $schema->drop();
}

$artifact['wallMs'] = round((microtime(true) - $started) * 1000, 1);
@mkdir(dirname($out), 0777, true);
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDOUT, 'infra-sensitivity written to ' . $out . PHP_EOL);
