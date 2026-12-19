<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\ObservationTax\LoopObservationState;
use HeavyWorld\ObservationTax\ObservedLoop;
use HeavyWorld\ObservationTax\ObservedRepresentationReader;
use HeavyWorld\ObservationTax\SqlObservationState;
use HeavyWorld\RepresentationTax\PaymentAttemptService;
use HeavyWorld\RepresentationTax\RepresentationCanonical;
use HeavyWorld\RepresentationTax\TransferMetrics;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['profile::', 'repetitions::', 'iterations::', 'out::']);
$profileName = (string) ($options['profile'] ?? 'full');
$repetitions = max(1, (int) ($options['repetitions'] ?? 5));
$loopIterations = max(100, (int) ($options['iterations'] ?? 20000));
$out = (string) ($options['out'] ?? 'benchmarks/results/observation-tax.json');
$started = microtime(true);

$profile = match ($profileName) {
    'probe' => WorldProfile::representationProbe(),
    'full' => WorldProfile::representation(),
    default => throw new RuntimeException('Unknown observation profile: ' . $profileName),
};

function median(array $values): float
{
    sort($values);
    $count = count($values);
    if ($count === 0) {
        return 0.0;
    }
    $middle = intdiv($count, 2);
    if ($count % 2 === 1) {
        return (float) $values[$middle];
    }
    return ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
}

/** @return array<string,mixed> */
function runObservationChild(array $arguments): array
{
    $command = [PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__) . '/bin/observation-tax-worker.php'];
    foreach ($arguments as $name => $value) {
        $command[] = '--' . $name . '=' . $value;
    }
    $started = microtime(true);
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start observation worker');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $parentWallMs = (microtime(true) - $started) * 1000;
    if ($exit !== 0) {
        throw new RuntimeException('Observation worker failed: ' . trim((string) $stderr));
    }
    $decoded = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException('Observation worker returned invalid JSON');
    }
    $decoded['parentWallMs'] = round($parentWallMs, 3);
    $decoded['stdoutBytes'] = strlen((string) $stdout);
    return $decoded;
}

/** @param iterable<array<array-key,mixed>> $rows @return array{rowCount:int,columnValueCount:int,bytesProxy:int} */
function transferFacts(iterable $rows): array
{
    $facts = ['rowCount' => 0, 'columnValueCount' => 0, 'bytesProxy' => 0];
    foreach ($rows as $row) {
        $facts['rowCount']++;
        $facts['columnValueCount'] += count($row);
        foreach ($row as $value) {
            $facts['bytesProxy'] += TransferMetrics::scalarBytes($value) + 1;
        }
    }
    return $facts;
}

/** @return array<string,mixed> */
function queryFacts(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $rows = [];
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
        if (!is_array($row)) {
            throw new RuntimeException('PDO returned a non-array reference row');
        }
        $rows[] = $row;
    }
    return transferFacts($rows);
}

/** @return array<string,array<string,mixed>> */
function sqlReferenceFacts(PDO $pdo): array
{
    $orders = queryFacts($pdo, 'SELECT id, reference, status, total_minor FROM orders ORDER BY id');
    $orderIds = array_map(static fn (array $row): int => (int) $row['id'], $pdo->query('SELECT id FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $places = implode(',', array_fill(0, count($orderIds), '?'));
    $lines = queryFacts($pdo, 'SELECT order_id, product_id, warehouse_id, quantity, unit_price_minor FROM order_lines WHERE order_id IN (' . $places . ') ORDER BY order_id, id', $orderIds);
    $payments = queryFacts($pdo, 'SELECT order_id, amount_minor, status FROM payment_attempts WHERE order_id IN (' . $places . ') ORDER BY order_id, id', $orderIds);
    $groupedRows = $orders['rowCount'] + $lines['rowCount'] + $payments['rowCount'];
    $groupedColumns = $orders['columnValueCount'] + $lines['columnValueCount'] + $payments['columnValueCount'];
    $groupedBytes = $orders['bytesProxy'] + $lines['bytesProxy'] + $payments['bytesProxy'];
    $orderCount = count($orderIds);

    $join = queryFacts($pdo, 'SELECT o.id AS order_id, o.reference, o.status, o.total_minor,
        l.id AS line_id, l.product_id, l.warehouse_id, l.quantity, l.unit_price_minor,
        p.id AS payment_id, p.amount_minor, p.status AS payment_status
        FROM orders o
        LEFT JOIN order_lines l ON l.order_id = o.id
        LEFT JOIN payment_attempts p ON p.order_id = o.id
        ORDER BY o.id, l.id, p.id');

    return [
        'grouped-reference' => [
            'statementCount' => 3,
            'rowCount' => $groupedRows,
            'columnValueCount' => $groupedColumns,
            'bytesProxy' => $groupedBytes,
            'fingerprintStatements' => ['orders.scan' => 1, 'lines.byOrderIds' => 1, 'payments.byOrderIds' => 1],
            'fingerprintRows' => ['orders.scan' => $orders['rowCount'], 'lines.byOrderIds' => $lines['rowCount'], 'payments.byOrderIds' => $payments['rowCount']],
        ],
        'repeated-queries' => [
            'statementCount' => 1 + (2 * $orderCount),
            'rowCount' => $groupedRows,
            'columnValueCount' => $groupedColumns,
            'bytesProxy' => $groupedBytes,
            'fingerprintStatements' => ['orders.scan' => 1, 'lines.byOrderId' => $orderCount, 'payments.byOrderId' => $orderCount],
            'fingerprintRows' => ['orders.scan' => $orders['rowCount'], 'lines.byOrderId' => $lines['rowCount'], 'payments.byOrderId' => $payments['rowCount']],
        ],
        'join-multiplied' => [
            'statementCount' => 1,
            'rowCount' => $join['rowCount'],
            'columnValueCount' => $join['columnValueCount'],
            'bytesProxy' => $join['bytesProxy'],
            'fingerprintStatements' => ['orders.joinedLinesPayments' => 1],
            'fingerprintRows' => ['orders.joinedLinesPayments' => $join['rowCount']],
        ],
    ];
}

function loopReferenceFacts(int $iterations): array
{
    return [
        'loop-reference' => [
            'itemOperations' => $iterations,
            'normalizeOperations' => $iterations,
            'totalDetailedOperations' => 2 * $iterations,
        ],
        'loop-redundant-normalization' => [
            'itemOperations' => $iterations,
            'normalizeOperations' => 2 * $iterations,
            'totalDetailedOperations' => 3 * $iterations,
        ],
    ];
}

/** @param list<array<string,mixed>> $samples @return array<string,mixed> */
function medianWallSample(array $samples): array
{
    usort($samples, static fn (array $a, array $b): int => (float) $a['workloadWallMs'] <=> (float) $b['workloadWallMs']);
    return $samples[intdiv(count($samples), 2)];
}

/** @param list<array<string,mixed>> $samples @return array<string,mixed> */
function summarizeSamples(array $samples): array
{
    $pick = static fn (callable $picker): array => array_map($picker, $samples);
    $observationSample = medianWallSample($samples);
    return [
        'sampleCount' => count($samples),
        'setupMs' => round(median($pick(static fn (array $s): float => (float) $s['setupMs'])), 3),
        'workloadWallMs' => round(median($pick(static fn (array $s): float => (float) $s['workloadWallMs'])), 3),
        'cpuMs' => round(median($pick(static fn (array $s): float => (float) $s['cpuMs'])), 3),
        'parentWallMs' => round(median($pick(static fn (array $s): float => (float) $s['parentWallMs'])), 3),
        'processStartupEstimateMs' => round(median($pick(static fn (array $s): float => max(0.0, (float) $s['parentWallMs'] - (float) $s['processSelfMs']))), 3),
        'retainedDuringReadBytes' => median($pick(static fn (array $s): int => (int) $s['memory']['afterRead']['usedBytes'] - (int) $s['memory']['before']['usedBytes'])),
        'peakDeltaBytes' => median($pick(static fn (array $s): int => (int) $s['memory']['afterRead']['peakBytes'] - (int) $s['memory']['before']['peakBytes'])),
        'retainedAfterReleaseBytes' => median($pick(static fn (array $s): int => (int) $s['memory']['afterRelease']['usedBytes'] - (int) $s['memory']['before']['usedBytes'])),
        'stdoutBytes' => median($pick(static fn (array $s): int => (int) $s['stdoutBytes'])),
        'aggregateExportMs' => round(median($pick(static fn (array $s): float => (float) ($s['aggregateExport']['exportMs'] ?? 0.0))), 3),
        'eventExportMs' => round(median($pick(static fn (array $s): float => (float) ($s['eventExport']['exportMs'] ?? 0.0))), 3),
        'eventExportBytes' => median($pick(static fn (array $s): int => (int) ($s['eventExport']['jsonBytes'] ?? 0))),
        'observation' => $observationSample['observation'] ?? [],
        'observationSampleRepetition' => $observationSample['repetition'] ?? null,
    ];
}

function observerLabel(array $config): string
{
    return $config['observer'] === 'o4' ? ($config['export'] ? 'o4-export' : 'o4-collect') : $config['observer'];
}

function fidelityForSql(array $sample, array $reference): array
{
    $observer = (string) $sample['observer'];
    if ($observer === 'o0' || $observer === 'o1') {
        return ['contract' => 'no in-path SQL events', 'structuralMatch' => null];
    }
    $observed = $sample['observation'];
    $checks = [
        'statementCount' => (int) ($observed['statementCount'] ?? -1) === (int) $reference['statementCount'],
        'rowCount' => (int) ($observed['rowCount'] ?? -1) === (int) $reference['rowCount'],
        'columnValueCount' => (int) ($observed['columnValueCount'] ?? -1) === (int) $reference['columnValueCount'],
    ];
    if ($observer !== 'o2') {
        $checks['bytesProxy'] = (int) ($observed['bytesProxy'] ?? -1) === (int) $reference['bytesProxy'];
        $checks['fingerprintStatements'] = $observed['fingerprintStatements'] == $reference['fingerprintStatements'];
        $checks['fingerprintRows'] = $observed['fingerprintRows'] == $reference['fingerprintRows'];
    }
    return ['contract' => $observer, 'checks' => $checks, 'structuralMatch' => !in_array(false, $checks, true)];
}

function fidelityForLoop(array $sample, array $reference): array
{
    $observer = (string) $sample['observer'];
    if ($observer === 'o0' || $observer === 'o1') {
        return ['contract' => 'no in-path loop events', 'structuralMatch' => null];
    }
    $counts = $sample['observation']['operationCounts'] ?? [];
    if ($observer === 'o2') {
        $checks = ['itemOperations' => (int) ($counts['item'] ?? -1) === (int) $reference['itemOperations']];
    } else {
        $checks = [
            'itemOperations' => (int) ($counts['item'] ?? -1) === (int) $reference['itemOperations'],
            'normalizeOperations' => (int) ($counts['normalize'] ?? -1) === (int) $reference['normalizeOperations'],
        ];
    }
    return ['contract' => $observer, 'checks' => $checks, 'structuralMatch' => !in_array(false, $checks, true)];
}

$schemaName = 'ot_' . bin2hex(random_bytes(4));
$recorder = new TransactionTaxRecorder();
$schema = TransactionCostSchema::create($schemaName, $recorder);
$samples = [];

try {
    $schema->pdo->exec('CREATE TABLE payment_attempts (
        id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
        order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
        amount_minor INTEGER NOT NULL CHECK (amount_minor >= 0),
        status TEXT NOT NULL CHECK (status IN (\'confirmed\', \'failed\')),
        created_at TIMESTAMPTZ NOT NULL
    )');
    $schema->pdo->exec('CREATE INDEX payment_attempts_order_idx ON payment_attempts(order_id)');
    $services = $schema->services('t1');
    (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed($profile);
    $paymentAttempts = new PaymentAttemptService($schema->db);
    foreach ($schema->db->fetchAll('SELECT id, total_minor FROM orders ORDER BY id') as $order) {
        $paymentAttempts->recordAttempt((int) $order['id'], (int) $order['total_minor'], 'failed');
        $paymentAttempts->recordAttempt((int) $order['id'], (int) $order['total_minor'], 'failed');
        $paymentAttempts->recordAttempt((int) $order['id'], (int) $order['total_minor'], 'confirmed');
    }

    $referencePdo = $schema->independentPdo();
    $sqlFacts = sqlReferenceFacts($referencePdo);
    $canonicalObserver = new SqlObservationState('o0');
    $canonicalPayload = ObservedRepresentationReader::read($referencePdo, 'grouped-reference', $canonicalObserver);
    $canonicalDigest = RepresentationCanonical::digest($canonicalPayload);
    unset($canonicalPayload, $canonicalObserver);
    $loopFacts = loopReferenceFacts($loopIterations);
    $loopItems = ObservedLoop::items($loopIterations);
    $loopReferenceChecksum = ObservedLoop::checksum($loopItems, 'loop-reference', new LoopObservationState('o0'));
    unset($loopItems);

    $observerConfigs = [
        ['observer' => 'o0', 'export' => false],
        ['observer' => 'o1', 'export' => false],
        ['observer' => 'o2', 'export' => false],
        ['observer' => 'o3', 'export' => false],
        ['observer' => 'o4', 'export' => false],
        ['observer' => 'o4', 'export' => true],
    ];
    $sqlWorkloads = ['grouped-reference', 'repeated-queries', 'join-multiplied'];
    $loopWorkloads = ['loop-reference', 'loop-redundant-normalization'];
    $jobs = [];
    foreach ($sqlWorkloads as $workload) {
        foreach ($observerConfigs as $config) {
            $jobs[] = ['kind' => 'sql', 'workload' => $workload] + $config;
        }
    }
    foreach ($loopWorkloads as $workload) {
        foreach ($observerConfigs as $config) {
            $jobs[] = ['kind' => 'loop', 'workload' => $workload] + $config;
        }
    }

    for ($repetition = 0; $repetition < $repetitions; $repetition++) {
        $passJobs = $repetition % 2 === 1 ? array_reverse($jobs) : $jobs;
        foreach ($passJobs as $job) {
            $args = [
                'kind' => $job['kind'],
                'workload' => $job['workload'],
                'observer' => $job['observer'],
                'export' => $job['export'] ? 1 : 0,
            ];
            if ($job['kind'] === 'sql') {
                $args['schema'] = $schemaName;
            } else {
                $args['iterations'] = $loopIterations;
            }
            $sample = runObservationChild($args);
            $sample['observerLabel'] = observerLabel($job);
            $sample['repetition'] = $repetition + 1;
            $expectedCanonical = $job['kind'] === 'sql' ? $canonicalDigest : $loopReferenceChecksum;
            $sample['canonicalMatch'] = $sample['canonical'] === $expectedCanonical;
            if (!$sample['canonicalMatch']) {
                throw new RuntimeException('Canonical output mismatch in ' . $job['kind'] . '/' . $job['workload']);
            }
            if ($job['kind'] === 'sql') {
                $sample['fidelity'] = fidelityForSql($sample, $sqlFacts[$job['workload']]);
            } else {
                $sample['fidelity'] = fidelityForLoop($sample, $loopFacts[$job['workload']]);
            }
            $samples[] = $sample;
            fwrite(STDERR, '.');
        }
    }
    fwrite(STDERR, "\n");
} finally {
    $schema->drop();
}

$cells = [];
foreach ($samples as $sample) {
    $key = $sample['kind'] . '/' . $sample['workload'] . '/' . $sample['observerLabel'];
    $cells[$key][] = $sample;
}
$summary = [];
foreach ($cells as $key => $cellSamples) {
    $first = $cellSamples[0];
    $summary[$key] = [
        'kind' => $first['kind'],
        'workload' => $first['workload'],
        'observer' => $first['observerLabel'],
        'median' => summarizeSamples($cellSamples),
        'structuralMatches' => array_values(array_unique(array_map(static fn (array $s): string => $s['fidelity']['structuralMatch'] === null ? 'not-in-contract' : ($s['fidelity']['structuralMatch'] ? 'match' : 'mismatch'), $cellSamples))),
    ];
}

$costs = [];
foreach ($summary as $key => $cell) {
    $baseKey = $cell['kind'] . '/' . $cell['workload'] . '/o0';
    $base = $summary[$baseKey]['median']['workloadWallMs'] ?? 0.0;
    $wall = $cell['median']['workloadWallMs'];
    $costs[$key] = [
        'setupMs' => $cell['median']['setupMs'],
        'wallMs' => $wall,
        'overheadVsO0Pct' => $base > 0 ? round((($wall / $base) - 1) * 100, 1) : null,
        'cpuMs' => $cell['median']['cpuMs'],
        'retainedDuringReadBytes' => $cell['median']['retainedDuringReadBytes'],
        'peakDeltaBytes' => $cell['median']['peakDeltaBytes'],
        'eventExportBytes' => $cell['median']['eventExportBytes'],
        'eventExportMs' => $cell['median']['eventExportMs'],
        'processStartupEstimateMs' => $cell['median']['processStartupEstimateMs'],
    ];
}

$rankings = [];
foreach (['sql' => $sqlWorkloads, 'loop' => $loopWorkloads] as $kind => $workloadNames) {
    foreach (array_map('observerLabel', $observerConfigs) as $label) {
        $values = [];
        foreach ($workloadNames as $workload) {
            $key = $kind . '/' . $workload . '/' . $label;
            if (isset($summary[$key])) {
                $values[$workload] = $summary[$key]['median']['workloadWallMs'];
            }
        }
        asort($values);
        $rankings[$kind][$label] = array_keys($values);
    }
}

$sqlUtility = [];
foreach (array_map('observerLabel', $observerConfigs) as $label) {
    $grouped = $summary['sql/grouped-reference/' . $label]['median']['observation'] ?? [];
    $repeated = $summary['sql/repeated-queries/' . $label]['median']['observation'] ?? [];
    $join = $summary['sql/join-multiplied/' . $label]['median']['observation'] ?? [];
    $hasSqlEvents = !in_array($label, ['o0', 'o1'], true);
    $repeatedDetection = !$hasSqlEvents ? 'inferential-coarse-only' : (((int) ($repeated['statementCount'] ?? 0)) > ((int) ($grouped['statementCount'] ?? 0)) ? 'detected' : 'not-detected');
    $joinDetection = !$hasSqlEvents ? 'inferential-coarse-only' : (((int) ($join['rowCount'] ?? 0)) > ((int) ($grouped['rowCount'] ?? 0)) ? 'detected' : 'not-detected');
    $sqlUtility[$label] = [
        'repeatedQueries' => [
            'detection' => $repeatedDetection,
            'localization' => isset($repeated['fingerprintStatements']['lines.byOrderId']) ? 'query-fingerprint' : 'not-in-contract',
            'explanation' => (($repeated['retainedEventCount'] ?? 0) > 0) ? 'retained-event-sequence' : 'not-in-contract',
        ],
        'joinMultiplication' => [
            'detection' => $joinDetection,
            'localization' => isset($join['fingerprintRows']['orders.joinedLinesPayments']) ? 'query-fingerprint' : 'not-in-contract',
            'explanation' => (($join['retainedEventCount'] ?? 0) > 0) ? 'retained-event-sequence' : 'not-in-contract',
        ],
    ];
}

$loopUtility = [];
foreach (array_map('observerLabel', $observerConfigs) as $label) {
    $reference = $summary['loop/loop-reference/' . $label]['median']['observation'] ?? [];
    $redundant = $summary['loop/loop-redundant-normalization/' . $label]['median']['observation'] ?? [];
    $counts = $redundant['operationCounts'] ?? [];
    $referenceCounts = $reference['operationCounts'] ?? [];
    $hasCallEvidence = isset($counts['normalize']);
    $detection = !$hasCallEvidence
        ? 'inferential-coarse-only'
        : (((int) $counts['normalize']) > ((int) ($referenceCounts['normalize'] ?? 0)) ? 'detected' : 'not-detected');
    $loopUtility[$label] = [
        'redundantNormalization' => [
            'detection' => $detection,
            'localization' => $hasCallEvidence ? 'operation-type-counter' : 'not-in-contract',
            'explanation' => (($redundant['retainedEventCount'] ?? 0) > 0) ? 'retained-event-sequence' : 'not-in-contract',
        ],
    ];
}

$distortion = [];
foreach (['sql' => $sqlWorkloads, 'loop' => $loopWorkloads] as $kind => $workloadNames) {
    $referenceWorkload = $workloadNames[0];
    foreach ($workloadNames as $workload) {
        if ($workload === $referenceWorkload) {
            continue;
        }
        $baseRatio = ($costs[$kind . '/' . $workload . '/o0']['wallMs'] ?? 0) / max(0.001, (float) ($costs[$kind . '/' . $referenceWorkload . '/o0']['wallMs'] ?? 1));
        foreach (['o3', 'o4-collect', 'o4-export'] as $label) {
            $observedRatio = ($costs[$kind . '/' . $workload . '/' . $label]['wallMs'] ?? 0) / max(0.001, (float) ($costs[$kind . '/' . $referenceWorkload . '/' . $label]['wallMs'] ?? 1));
            $distortion[$kind . '/' . $workload . '/' . $label] = [
                'uninstrumentedCostRatio' => round($baseRatio, 3),
                'observedCostRatio' => round($observedRatio, 3),
                'ratioDistortion' => round($observedRatio / max(0.001, $baseRatio), 3),
            ];
        }
    }
}

$artifact = [
    'schemaVersion' => 1,
    'suite' => 'observation-tax-feasibility',
    'generatedAt' => gmdate('c'),
    'profile' => [
        'name' => $profile->name,
        'orders' => $profile->orders,
        'linesPerOrder' => $profile->linesPerOrder,
        'repetitions' => $repetitions,
        'loopIterations' => $loopIterations,
    ],
    'environment' => [
        'php' => PHP_VERSION,
        'postgresql' => (string) $referencePdo->query('SHOW server_version')->fetchColumn(),
        'kalyDb' => InstalledVersions::getVersion('lekoala/kaly-db'),
        'kalyTests' => InstalledVersions::getVersion('lekoala/kaly-tests'),
        'note' => 'single local environment; timings are supporting evidence only',
    ],
    'observerContracts' => [
        'o0' => 'no in-path observation; external harness timing only',
        'o1' => 'coarse wall, CPU and memory measurements around the workload',
        'o2' => 'lightweight aggregated structural counters without row byte accounting or fingerprints',
        'o3' => 'detailed aggregated timings, byte proxies and query/operation fingerprints; no retained events',
        'o4-collect' => 'retained detailed events without event serialization/export',
        'o4-export' => 'retained detailed events plus JSON serialization/export cost',
    ],
    'timingSemantics' => [
        'sql.driverMs' => 'sum of disjoint PDO prepare/execute/fetch boundary intervals; observer bookkeeping and PHP canonical assembly are outside those intervals, so driverMs is not total workload time',
        'loop.normalizeMs' => 'disjoint child intervals around normalize calls; each interval excludes the bookkeeping performed after that interval closes',
        'loop.itemMs' => 'inclusive per-item duration containing nested normalize intervals, nested observer bookkeeping, checksum mixing and other in-loop body work; nested durations are therefore non-additive',
        'cellObservation' => 'the observation object in each cell summary comes from the median-wall sample rather than mixing timing fields from different repetitions; raw samples retain every repetition',
    ],
    'reference' => [
        'canonicalDigest' => $canonicalDigest,
        'loopChecksum' => $loopReferenceChecksum,
        'sqlFacts' => $sqlFacts,
        'loopFacts' => $loopFacts,
        'note' => 'reference facts are independently computed in the parent before measurement; absence of an observation in o0/o1 is a contract boundary, not a fidelity defect',
    ],
    'cells' => $summary,
    'costs' => $costs,
    'rankings' => $rankings,
    'distortion' => $distortion,
    'utility' => ['sql' => $sqlUtility, 'loop' => $loopUtility],
    'samples' => $samples,
    'limits' => [
        'zendtop is not executed in this feasibility probe; prior pinned artifacts already establish material and variable profiler overhead, and a dedicated docker build is required because host PHP cannot load dynamic extensions',
        'PostgreSQL statistics and pg_stat_activity polling are inventoried but not measured here; concurrency observation is explicitly deferred',
        'processStartupEstimateMs is parent wall minus child self time and includes process creation, PHP/autoload initialization, output transport and process teardown; setupMs separately covers in-child connection/warmup or input generation',
        'o1 shares the same read path as o0 by design; its cost is the coarse measurement boundary, while external harness timing remains necessary for comparison',
        'inline aggregation is fused with collection in o2/o3/o4; aggregate serialization is measured, but aggregate production and post-hoc analysis CPU cost are not isolated in this feasibility probe',
        'loop and SQL wall-time overheads are noise-sensitive in fresh short-lived processes; negative overhead cells are preserved as noise evidence',
    ],
    'wallSeconds' => round(microtime(true) - $started, 3),
];

$directory = dirname($out);
if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
    throw new RuntimeException('Cannot create observation output directory: ' . $directory);
}
file_put_contents($out, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
fwrite(STDERR, "wrote {$out}\n");
