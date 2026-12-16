<?php

declare(strict_types=1);

use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\QueryCost\OrderHistory;
use HeavyWorld\QueryCost\Q0EfficientOrderHistory;
use HeavyWorld\QueryCost\Q1NPlusOneOrderHistory;
use HeavyWorld\QueryCost\Q2RepeatedReadOrderHistory;
use HeavyWorld\QueryCost\Q3DistinctShapeOrderHistory;
use HeavyWorld\QueryCost\Q4BatchedOrderHistory;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;
use Kaly\Db\Database;
use Kaly\Db\QueryRecorder;
use Kaly\Db\QueryReport;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['scales::', 'out::', 'skip-server::']);
$scales = array_map('intval', array_filter(explode(',', (string) ($options['scales'] ?? '1,10,25,50,100'))));
$out = (string) ($options['out'] ?? 'benchmarks/results/query-cost.json');
$skipServer = isset($options['skip-server']);
$started = microtime(true);

$schemaName = 'qc_' . bin2hex(random_bytes(4));
$recorder = new TransactionTaxRecorder();
$schema = TransactionCostSchema::create($schemaName, $recorder);

$artifact = [
    'suite' => 'query-cost',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'php' => PHP_VERSION,
        'kalyDb' => Composer\InstalledVersions::getVersion('lekoala/kaly-db'),
        'kalyTests' => Composer\InstalledVersions::getVersion('lekoala/kaly-tests'),
    ],
    'scales' => $scales,
];

try {
    // Fixture construction through the real services, committed environment.
    $services = $schema->services('t1');
    (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed(WorldProfile::small());
    $scaleCustomers = [];
    foreach ($scales as $scale) {
        $customerId = $services['customers']->register('scale-' . $scale . '@example.com', 'Scale ' . $scale);
        for ($i = 0; $i < $scale; $i++) {
            $reference = 'QC-' . $scale . '-' . $i;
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

    // Measured database: same disposable schema, observation enabled with
    // parameter fingerprints explicitly turned on (P2.3 requirement).
    $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
    $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
    $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('SET search_path TO ' . $schemaName);
    $queryRecorder = new QueryRecorder();
    $db = new Database($pdo, observer: $queryRecorder->record(...), parameterFingerprints: true);

    $variants = [
        'q0' => new Q0EfficientOrderHistory($db),
        'q1' => new Q1NPlusOneOrderHistory($db),
        'q2' => new Q2RepeatedReadOrderHistory($db),
        'q3' => new Q3DistinctShapeOrderHistory($db),
        'q4' => new Q4BatchedOrderHistory($db),
    ];

    // Correctness: identical observable results across variants.
    $correctness = [];
    foreach ($scales as $scale) {
        $reference = null;
        $mismatches = [];
        foreach ($variants as $name => $variant) {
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

    // Scaling measurements: one capture per variant/scale cell.
    $cells = [];
    foreach ($variants as $name => $variant) {
        foreach ($scales as $scale) {
            $report = $queryRecorder->capture(static function () use ($variant, $scaleCustomers, $scale): void {
                $variant->history($scaleCustomers[$scale]);
            });
            $cells[] = exportCell($name, $scale, $report, $scaleCustomers[$scale]);
        }
    }
    $artifact['cells'] = $cells;

    // P2.3 diagnostic probes.
    $diagnostics = [];

    // Positive instrumentation canary: a sentinel query must be observed.
    $canary = $queryRecorder->capture(static function () use ($db): void {
        $db->fetchValue('SELECT 1 WHERE 1 = ?', [1]);
    });
    $diagnostics['canary'] = [
        'queryCount' => $canary->queryCount(),
        'observed' => $canary->queryCount() === 1,
    ];

    // Inclusive nested captures: the outer capture must include inner events.
    $outer = $queryRecorder->open();
    $inner = $queryRecorder->capture(static function () use ($db): void {
        $db->fetchValue('SELECT 1');
    });
    $db->fetchValue('SELECT 2');
    $outerReport = $outer->close();
    $diagnostics['nestedCapture'] = [
        'innerQueries' => $inner->queryCount(),
        'outerQueries' => $outerReport->queryCount(),
        'inclusive' => $outerReport->queryCount() === 2 && $inner->queryCount() === 1,
    ];

    // Assertion propagation outside the application error boundary: capture()
    // rethrows by design, so failure-tolerant measurement uses open()/close()
    // and asserts afterwards.
    $capture = $queryRecorder->open();
    $caught = null;
    try {
        $db->fetchValue('SELECT 1');
        throw new RuntimeException('simulated application failure');
    } catch (RuntimeException $error) {
        $caught = $error->getMessage();
    }
    $failureReport = $capture->close();
    $assertionFired = false;
    if ($failureReport->queryCount() !== 1) {
        $assertionFired = true;
    }
    $diagnostics['failureBoundary'] = [
        'applicationError' => $caught,
        'queriesStillMeasured' => $failureReport->queryCount(),
        'assertionRunsAfterClose' => !$assertionFired,
    ];

    // Fingerprint verification: parameterized queries must be fingerprinted.
    $fingerprints = $queryRecorder->capture(static function () use ($db): void {
        $db->fetchValue('SELECT 1 WHERE 1 = ?', [1]);
    });
    $diagnostics['fingerprints'] = [
        'queryCount' => $fingerprints->queryCount(),
        'fingerprintedQueryCount' => $fingerprints->fingerprintedQueryCount(),
        'enabled' => $fingerprints->fingerprintedQueryCount() === $fingerprints->queryCount() && $fingerprints->queryCount() > 0,
    ];

    // Observation boundary: transaction control and native PDO bypass the recorder.
    // The transaction manager is wired to the SAME measured Database, so the probe
    // is meaningful: its BEGIN/COMMIT/savepoint SQL runs through native PDO calls
    // underneath the instrumented layer rather than through Database::execute.
    $measuredTransactions = new \Kaly\Db\TransactionManager($db);
    $boundary = $queryRecorder->capture(static function () use ($measuredTransactions, $pdo): void {
        $measuredTransactions->begin();
        $measuredTransactions->createSavepoint('qc_probe');
        $measuredTransactions->releaseSavepoint('qc_probe');
        $measuredTransactions->commit();
        $pdo->query('SELECT 42');
    });
    $controlShapes = 0;
    foreach ($boundary->events() as $event) {
        $normalized = strtoupper(trim($event->sql));
        if (in_array($normalized, ['BEGIN', 'COMMIT', 'ROLLBACK'], true) || str_contains($normalized, '42')) {
            $controlShapes++;
        }
    }
    $diagnostics['observationBoundary'] = [
        'capturedQueries' => $boundary->queryCount(),
        'transactionControlOrNativePdoVisible' => $controlShapes,
        'boundaryConfirmed' => $boundary->queryCount() === 0,
    ];

    // P2.4 legitimate repetition: read-verify-write-read consistency check on
    // the same row produces duplicate reads that are not a regression.
    $legitCapture = $queryRecorder->capture(static function () use ($db): void {
        $before = $db->fetchOne('SELECT product_id, warehouse_id, reserved FROM stock_levels WHERE product_id = ? AND warehouse_id = ?', [1, 1]);
        $db->execute('UPDATE stock_levels SET reserved = reserved + 1 WHERE product_id = ? AND warehouse_id = ? AND on_hand - reserved >= 1', [1, 1]);
        $after = $db->fetchOne('SELECT product_id, warehouse_id, reserved FROM stock_levels WHERE product_id = ? AND warehouse_id = ?', [1, 1]);
        if ($before === null || $after === null || (int) $after['reserved'] !== (int) $before['reserved'] + 1) {
            throw new RuntimeException('consistency check failed');
        }
        $db->execute('UPDATE stock_levels SET reserved = reserved - 1 WHERE product_id = ? AND warehouse_id = ?', [1, 1]);
    });
    $diagnostics['legitimateRepetition'] = exportReportFacts($legitCapture) + [
        'justification' => 'explicit before/after consistency verification of one guarded write; the repetition is the point of the check, not an accident',
        'exemption' => 'local to this consistency-check operation, bounded to one row, must remain visible in reports',
    ];

    $artifact['diagnostics'] = $diagnostics;

    // Request-scoped measurement: dedicated probe server, one capture per HTTP request.
    if (!$skipServer) {
        $artifact['requestScope'] = measureRequestScope($schemaName, $scaleCustomers[min($scales)], $dsn, $user, $password);
    }
} finally {
    $schema->drop();
}

$artifact['wallMs'] = round((microtime(true) - $started) * 1000, 1);
@mkdir(dirname($out), 0777, true);
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDOUT, 'query-cost written to ' . $out . PHP_EOL);

/** @return array<string,mixed> */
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
        'writeCount' => $report->writeCount(),
        'distinctShapeCount' => count($report->sqlShapes()),
        'repeatedReadShapeCount' => count($report->repeatedReads()),
        'duplicateReadShapeCount' => count($report->duplicateReads()),
        'fingerprintedQueryCount' => $report->fingerprintedQueryCount(),
        'durationMs' => round($report->durationMs(), 4),
        'shapes' => $shapes,
    ];
}

/** @return array<string,mixed> */
function exportCell(string $variant, int $scale, QueryReport $report, int $customerId): array
{
    return exportReportFacts($report) + [
        'variant' => $variant,
        'scale' => $scale,
        'customerId' => $customerId,
    ];
}

/** @return array<string,mixed> */
function measureRequestScope(string $schemaName, int $customerId, string $dsn, string $user, string $password): array
{
    $port = findFreePort();
    $server = implode(' ', [
        'QC_SCHEMA=' . escapeshellarg($schemaName),
        'QC_DSN=' . escapeshellarg($dsn),
        'QC_USER=' . escapeshellarg($user),
        'QC_PASSWORD=' . escapeshellarg($password),
        'php -S 127.0.0.1:' . $port,
        escapeshellarg(dirname(__FILE__) . '/query-cost-server.php'),
        '> /tmp/qc-server.log 2>&1 & echo $!',
    ]);
    $pid = (int) exec($server);
    try {
        $headers = null;
        $body = null;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            usleep(100_000);
            $context = stream_context_create(['http' => ['timeout' => 2.0]]);
            $body = @file_get_contents('http://127.0.0.1:' . $port . '/history?customer=' . $customerId . '&variant=q1', false, $context);
            if ($body !== false) {
                $headers = [];
                foreach (($http_response_header ?? []) as $line) {
                    if (str_starts_with(strtolower($line), 'x-query-')) {
                        [$key, $value] = array_map('trim', explode(':', $line, 2));
                        $headers[$key] = $value;
                    }
                }
                break;
            }
        }
        return [
            'responded' => $body !== false,
            'headers' => $headers ?? [],
            'customer' => $customerId,
        ];
    } finally {
        // Stop exactly the process owned by this experiment — never a pattern
        // kill that could hit another agent's server.
        if ($pid > 0) {
            exec('kill ' . $pid . ' 2>/dev/null');
        }
    }
}

function findFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Could not allocate a probe port');
    }
    $name = stream_socket_get_name($socket, false);
    fclose($socket);
    if (!is_string($name) || !str_contains($name, ':')) {
        throw new RuntimeException('Could not determine the probe port');
    }
    return (int) substr($name, (int) strrpos($name, ':') + 1);
}
