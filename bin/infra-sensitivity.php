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
$reps = max(1, (int) ($options['reps'] ?? 5));
$out = (string) ($options['out'] ?? 'benchmarks/results/infra-sensitivity.json');
$started = microtime(true);

$schemaName = 'is_' . bin2hex(random_bytes(4));
$recorder = new TransactionTaxRecorder();
$schema = TransactionCostSchema::create($schemaName, $recorder);

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';

// Nominal one-way delay levels of the proxy, in milliseconds. The baseline is
// a direct connection. What matters for interpretation is the MEASURED
// round-trip latency per level, recorded below — nominal values are only the
// mechanism input.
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
        'variants' => 'P2 variants reused unchanged: q0 constant-count, q1 N+1, q4 batched chunks of 25',
        'mechanism' => 'experiment-local PHP stream_select TCP proxy delaying each network flight by the nominal one-way latency; microsecond-resolution event loop, reads never blocked behind sleeps, bursts pipeline per flight; no host-wide network settings',
        'roundTripMeasurement' => 'median wall time of repeated SELECT 1 (simple protocol) and prepared parameterized SELECT measured before each benchmark group',
        'protocolChunks' => 'client+server TCP chunks relayed per workload connection; approximate protocol evidence only, TCP segmentation does not map exactly to PostgreSQL messages',
    ],
];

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

    $measureEndpoint = static function (int $port, ?string $statsFile) use ($user, $password, $scale, $reps, $customerId, $schemaName): array {
        $dsnP = 'pgsql:host=127.0.0.1;port=' . $port . ';dbname=heavy_world_test';
        // Round-trip characterization before the benchmark group.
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
        sort($simple);
        sort($prepared);
        $reused = [];
        $st2 = $probe->prepare('SELECT 1 WHERE 1 = ?');
        for ($i = 0; $i < 30; $i++) {
            $t = microtime(true);
            $st2->execute([1]);
            $st2->fetchAll();
            $reused[] = (microtime(true) - $t) * 1000;
        }
        sort($reused);
        $probe = null;
        $roundTrip = [
            'simpleMedianMs' => round($simple[15], 4),
            'simpleP90Ms' => round($simple[27], 4),
            'preparedMedianMs' => round($prepared[15], 4),
            'preparedP90Ms' => round($prepared[27], 4),
            'reusedPreparedMedianMs' => round($reused[15], 4),
            'note' => 'simple=pdo->query simple protocol, prepared=fresh prepare+execute per iteration, reusedPrepared=statement prepared once and re-executed; diverging costs are protocol-round-trip evidence, not SQL statement count',
        ];

        // Protocol cost of connection setup alone: one empty connection.
        if ($statsFile !== null) {
            $c = new PDO($dsnP, $user, $password);
            $c = null;
            usleep(200000);
        }

        // Workloads: one fresh connection per repetition of each variant, so the
        // proxy chunk statistics close with the connection.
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
        $emptyChunks = null;
        $workloads = [];
        foreach (['q0', 'q1', 'q4'] as $variant) {
            $wall = [];
            $queryCounts = [];
            $chunks = [];
            $baseTotals = $statsFile !== null ? $readTotals($statsFile) : [];
            for ($rep = 0; $rep < $reps; $rep++) {
                $pdo = new PDO($dsnP, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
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
                $wall[] = (microtime(true) - $t) * 1000;
                $queryCounts[] = $report->queryCount();
                $pdo = null;
                usleep(100000);
            }
            // Per-connection protocol chunks: the proxy appends a cumulative
            // snapshot when a connection closes. The connections of this variant
            // are those appended after the variant started; successive deltas
            // approximate the cost of one connection each.
            if ($statsFile !== null) {
                usleep(300000);
                $totals = $readTotals($statsFile);
                $newTotals = array_slice($totals, count($baseTotals));
                $previous = end($baseTotals) ?: 0;
                foreach ($newTotals as $total) {
                    $chunks[] = $total - $previous;
                    $previous = $total;
                }
                // The empty setup connection is the second line of the level.
                if (count($totals) >= 2) {
                    $emptyChunks = $totals[1] - $totals[0];
                }
            }
            sort($wall);
            $workloads[$variant] = [
                'wallMedianMs' => round($wall[(int) (($reps - 1) / 2)], 3),
                'wallMinMs' => round($wall[0], 3),
                'wallMaxMs' => round($wall[$reps - 1], 3),
                'wallAllMs' => array_map(static fn (float $v): float => round($v, 3), $wall),
                'queryCount' => $queryCounts[0],
                'proxyChunksPerConnection' => $chunks,
                'proxyChunksMedian' => $chunks === [] ? null : (static function (array $c): int {
                    sort($c);
                    return $c[(int) ((count($c) - 1) / 2)];
                })($chunks),
            ];
        }
        return ['roundTrip' => $roundTrip, 'emptyConnectionChunks' => $emptyChunks, 'workloads' => $workloads];
    };

    $levels = [];

    // Baseline: direct connection, no proxy.
    $levels[] = ['label' => 'baseline-direct', 'nominalOneWayMs' => null] + $measureEndpoint(55432, null);

    // Proxied levels. port0 is a control measuring proxy overhead at zero delay.
    $proxyBin = dirname(__DIR__) . '/benchmarks/infra/latency-proxy.php';
    foreach ([0.0, ...array_filter($nominalLevels, static fn (float $v): bool => $v > 0)] as $delay) {
        $statsFile = sys_get_temp_dir() . '/is-stats-' . getmypid() . '-' . str_replace('.', '_', (string) $delay) . '.jsonl';
        @unlink($statsFile);
        $port = 56000 + (int) ($delay * 1000) + random_int(0, 50);
        $cmd = PHP_BINARY . ' ' . escapeshellarg($proxyBin) . ' ' . $port . ' 55432 ' . $delay . ' ' . escapeshellarg($statsFile) . ' >/dev/null 2>&1';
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
