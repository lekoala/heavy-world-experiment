<?php

declare(strict_types=1);

use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\MemoizationCost\CustomerGateway;
use HeavyWorld\MemoizationCost\DemandRecorder;
use HeavyWorld\MemoizationCost\M0EfficientHistory;
use HeavyWorld\MemoizationCost\M1RedundantHistory;
use HeavyWorld\MemoizationCost\M2MemoizedRedundantHistory;
use HeavyWorld\MemoizationCost\M3ExplicitReuseHistory;
use HeavyWorld\MemoizationCost\M4ComposedConsumersHistory;
use HeavyWorld\MemoizationCost\ScopedMemoizer;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;
use Kaly\Db\Database;
use Kaly\Db\QueryRecorder;
use Kaly\Db\QueryReport;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['scales::', 'out::']);
$scales = array_map('intval', array_filter(explode(',', (string) ($options['scales'] ?? '1,10,25,50,100'))));
$out = (string) ($options['out'] ?? 'benchmarks/results/memoization-cost.json');
$started = microtime(true);

$schemaName = 'mc_' . bin2hex(random_bytes(4));
$recorder = new TransactionTaxRecorder();
$schema = TransactionCostSchema::create($schemaName, $recorder);

$artifact = [
    'suite' => 'memoization-cost',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'php' => PHP_VERSION,
        'kalyDb' => Composer\InstalledVersions::getVersion('lekoala/kaly-db'),
        'kalyTests' => Composer\InstalledVersions::getVersion('lekoala/kaly-tests'),
    ],
    'scales' => $scales,
];

/**
 * variant name => [class, memoized]
 * m4plain/m4memo are the same legitimate composition measured without and
 * with scoped memoization at the shared gateway.
 */
$variantShapes = [
    'm0' => [M0EfficientHistory::class, false],
    'm1' => [M1RedundantHistory::class, false],
    'm2' => [M2MemoizedRedundantHistory::class, true],
    'm3' => [M3ExplicitReuseHistory::class, false],
    'm4plain' => [M4ComposedConsumersHistory::class, false],
    'm4memo' => [M4ComposedConsumersHistory::class, true],
];

try {
    // Fixture construction through the real services, committed environment,
    // identical to the P2 protocol.
    $services = $schema->services('t1');
    (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed(WorldProfile::small());
    $scaleCustomers = [];
    foreach ($scales as $scale) {
        $customerId = $services['customers']->register('scale-' . $scale . '@example.com', 'Scale ' . $scale);
        for ($i = 0; $i < $scale; $i++) {
            $reference = 'MC-' . $scale . '-' . $i;
            $orderId = $services['orders']->placeOrder($reference, $customerId, [
                ['productId' => 1 + ($i % 4), 'warehouseId' => 1, 'quantity' => 1],
            ]);
            if ($i % 3 === 0) {
                $services['orders']->confirmPayment($orderId);
            }
        }
        $scaleCustomers[$scale] = $customerId;
    }
    $artifact['fixture'] = ['scaleCustomers' => $scaleCustomers];

    $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
    $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
    $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('SET search_path TO ' . $schemaName);
    $queryRecorder = new QueryRecorder();
    $db = new Database($pdo, observer: $queryRecorder->record(...), parameterFingerprints: true);

    $makeVariant = static function (string $class, bool $memoized) use ($db): array {
        // One measurement scope: demand recorder, memoizer lifetime and
        // gateway are created together and never reused across cells.
        $demand = new DemandRecorder();
        $memoizer = $memoized ? new ScopedMemoizer() : null;
        $gateway = new CustomerGateway($db, $demand, $memoizer);
        return [new $class($db, $demand, $gateway), $demand, $memoizer];
    };

    // Correctness: identical observable results across variants.
    $correctness = [];
    foreach ($scales as $scale) {
        $reference = null;
        $mismatches = [];
        foreach ($variantShapes as $name => [$class, $memoized]) {
            [$variant] = $makeVariant($class, $memoized);
            $result = $variant->history($scaleCustomers[$scale]);
            $encoded = json_encode($result);
            if ($reference === null) {
                $reference = $encoded;
            } elseif ($encoded !== $reference) {
                $mismatches[] = $name;
            }
        }
        $correctness[$scale] = ['identical' => $mismatches === [], 'mismatches' => $mismatches];
    }
    $artifact['correctness'] = $correctness;

    // Scaling measurements. Each cell is one memoization scope containing two
    // sequential invocations of the same operation: the first call is the cold
    // scope, the second exposes repetition inside the same scope.
    $cells = [];
    foreach ($variantShapes as $name => [$class, $memoized]) {
        foreach ($scales as $scale) {
            [$variant, $demand, $memoizer] = $makeVariant($class, $memoized);
            $customerId = $scaleCustomers[$scale];
            $calls = [];
            foreach (['cold', 'repeated'] as $position) {
                $demand->reset();
                $memoBefore = $memoizer?->stats() ?? ['lookups' => 0, 'hits' => 0, 'misses' => 0, 'entries' => 0];
                $wallStart = microtime(true);
                $result = null;
                $report = $queryRecorder->capture(static function () use ($variant, $customerId, &$result): void {
                    $result = $variant->history($customerId);
                });
                $resultHash = md5((string) json_encode($result));
                $wallMs = (microtime(true) - $wallStart) * 1000;
                $memoAfter = $memoizer?->stats() ?? ['lookups' => 0, 'hits' => 0, 'misses' => 0, 'entries' => 0];
                $memoDelta = [
                    'lookups' => $memoAfter['lookups'] - $memoBefore['lookups'],
                    'hits' => $memoAfter['hits'] - $memoBefore['hits'],
                    'misses' => $memoAfter['misses'] - $memoBefore['misses'],
                ];
                $calls[] = [
                    'position' => $position,
                    'resultHash' => $resultHash,
                    'demand' => $demand->snapshot(),
                    'memo' => $memoDelta,
                    'sql' => exportReportFacts($report),
                    'wallMs' => round($wallMs, 3),
                ];
            }
            $cells[] = [
                'variant' => $name,
                'scale' => $scale,
                'customerId' => $customerId,
                'memoized' => $memoized,
                'entriesRetained' => $memoizer?->stats()['entries'] ?? 0,
                'warmResultIdentical' => count(array_unique(array_column($calls, 'resultHash'))) === 1,
                'calls' => $calls,
            ];
        }
    }
    $artifact['cells'] = $cells;

    // Cardinality probe: entries grow with distinct keys, not demand volume.
    // One memoized scope reads each distinct scale customer twice; entries
    // must equal the number of distinct customers.
    $probeDemand = new DemandRecorder();
    $probeMemo = new ScopedMemoizer();
    $probeGateway = new CustomerGateway($db, $probeDemand, $probeMemo);
    foreach (array_values($scaleCustomers) as $probeCustomer) {
        $probeGateway->read($probeCustomer);
        $probeGateway->read($probeCustomer);
    }
    $probeStats = $probeMemo->stats();
    $artifact['cardinalityProbe'] = [
        'distinctCustomers' => count($scaleCustomers),
        'reads' => 2 * count($scaleCustomers),
        'entries' => $probeStats['entries'],
        'hits' => $probeStats['hits'],
        'misses' => $probeStats['misses'],
    ];
} finally {
    $schema->drop();
}

$artifact['wallMs'] = round((microtime(true) - $started) * 1000, 1);

$dir = dirname($out);
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ', $out, "\n";

function exportReportFacts(QueryReport $report): array
{
    $shapes = [];
    foreach ($report->sqlShapes() as $shape) {
        $shapes[] = [
            'sql' => strlen($shape->sql) > 110 ? substr($shape->sql, 0, 107) . '...' : $shape->sql,
            'executions' => $shape->executions,
            'distinctParameterSets' => $shape->distinctParameterSets,
            'duplicateExecutions' => $shape->duplicateExecutions,
            'durationMs' => round($shape->durationMs, 4),
        ];
    }
    return [
        'queryCount' => $report->queryCount(),
        'readCount' => $report->readCount(),
        'duplicateReadShapeCount' => count($report->duplicateReads()),
        'durationMs' => round($report->durationMs(), 4),
        'shapes' => $shapes,
    ];
}
