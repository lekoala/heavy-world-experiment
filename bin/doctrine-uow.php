<?php

declare(strict_types=1);

use HeavyWorld\DoctrineUow\DoctrineShop;
use HeavyWorld\DoctrineUow\DoctrineWorld;
use HeavyWorld\DoctrineUow\Entity\StockLevel;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['out::']);
$out = (string) ($options['out'] ?? 'benchmarks/results/doctrine-uow-correctness.json');
$started = microtime(true);

$digestSql = [
    'orders' => 'SELECT COUNT(*) FROM orders',
    'orderLines' => 'SELECT COUNT(*) FROM order_lines',
    'payments' => 'SELECT COUNT(*) FROM payments',
    'stockMovements' => 'SELECT COUNT(*) FROM stock_movements',
    'reservedTotal' => 'SELECT COALESCE(SUM(reserved), 0) FROM stock_levels',
    'orderTotal' => 'SELECT COALESCE(SUM(total_minor), 0) FROM orders',
];

/** @return array{0:TransactionCostSchema,1:DoctrineWorld,2:HeavyWorld\DoctrineUow\ControlMeter} */
function seededWorld(string $suffix): array
{
    $schemaName = 'duow_' . $suffix . '_' . bin2hex(random_bytes(3));
    $recorder = new TransactionTaxRecorder();
    $schema = TransactionCostSchema::create($schemaName, $recorder);
    $services = $schema->services('t1');
    (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed(WorldProfile::probe());
    [$world, $meter] = DoctrineWorld::connect($schemaName);
    return [$schema, $world, $meter];
}

/** @return array<string,int> */
function digest(TransactionCostSchema $schema, array $digestSql): array
{
    $result = [];
    foreach ($digestSql as $key => $sql) {
        $result[$key] = (int) $schema->db->fetchValue($sql);
    }
    return $result;
}

/**
 * @param list<array{productId:int,warehouseId:int,quantity:int}> $lines
 * @return array<string,mixed>
 */
function runWorkflow(DoctrineWorld $world, TransactionCostSchema $schema, string $variant, array $lines, array $digestSql): array
{
    $shop = new DoctrineShop($world->em, $world->connection);
    $operations = [];
    $meter = $world->meter;

    $record = static function (string $operation, callable $fn) use ($meter, &$operations): mixed {
        $meter->reset();
        $start = microtime(true);
        $result = $fn();
        $wallMs = (microtime(true) - $start) * 1000;
        $operations[$operation] = $meter->export() + ['wallMs' => round($wallMs, 3)];
        return $result;
    };

    $firstId = $record('place-1', static fn (): int => $shop->placeOrder($variant, 'DWF-' . $variant . '-1', 1, $lines));
    $record('cancel', static function () use ($shop, $variant, $firstId): void {
        $shop->cancelOrder($variant, $firstId);
    });
    $secondId = $record('place-2', static fn (): int => $shop->placeOrder($variant, 'DWF-' . $variant . '-2', 1, $lines));
    $record('pay', static function () use ($shop, $variant, $secondId): void {
        $shop->confirmPayment($variant, $secondId);
    });

    return ['operations' => $operations, 'digest' => digest($schema, $digestSql)];
}

$report = ['suite' => 'doctrine-uow-correctness', 'generatedAt' => gmdate('c'), 'probes' => []];
$probeLines = [
    ['productId' => 1, 'warehouseId' => 1, 'quantity' => 1],
    ['productId' => 2, 'warehouseId' => 1, 'quantity' => 1],
];

// 1. Workflow equivalence across variants.
$equivalence = [];
foreach (['d1', 'd2', 'd3', 'd4', 'd5'] as $variant) {
    [$schema, $world] = seededWorld('eq' . $variant);
    try {
        $equivalence[$variant] = runWorkflow($world, $schema, $variant, $probeLines, $digestSql);
    } finally {
        $schema->drop();
        $world->drop();
    }
}
$digests = array_map(static fn (array $r): array => $r['digest'], $equivalence);
$report['probes']['equivalence'] = [
    'variants' => $equivalence,
    'digests' => $digests,
    'identical' => count(array_unique(array_map(static fn (array $d): string => json_encode($d), $digests))) === 1,
];

// 2. Flush without changes emits no transaction control.
[$schema, $world, $meter] = seededWorld('noop');
try {
    $meter->reset();
    $world->em->flush();
    $report['probes']['flush-no-changes'] = ['control' => $meter->export()];
} finally {
    $schema->drop();
    $world->drop();
}

// 3. Mid-placement business validation failure (second line references an inactive/unknown product).
$failureLines = [
    ['productId' => 1, 'warehouseId' => 1, 'quantity' => 1],
    ['productId' => 999999, 'warehouseId' => 1, 'quantity' => 1],
];
$validation = [];
foreach (['d1', 'd2', 'd3', 'd4', 'd5', 'd6'] as $variant) {
    [$schema, $world, $meter] = seededWorld('val' . $variant);
    try {
        $meter->reset();
        $shop = new DoctrineShop($world->em, $world->connection);
        $error = null;
        try {
            $shop->placeOrder($variant, 'DWV-' . $variant, 1, $failureLines);
        } catch (\Throwable $caught) {
            $error = $caught->getMessage();
        }
        $uow = $world->em->isOpen() ? $world->em->getUnitOfWork() : null;
        $pendingInsertions = $uow !== null ? count($uow->getScheduledEntityInsertions()) : null;
        $validation[$variant] = [
            'error' => $error,
            'emOpen' => $world->em->isOpen(),
            'pendingInsertions' => $pendingInsertions,
            'control' => $meter->export(),
            'ordersRows' => (int) $schema->db->fetchValue('SELECT COUNT(*) FROM orders WHERE reference = ?', ['DWV-' . $variant]),
            'stockMovementRows' => (int) $schema->db->fetchValue('SELECT COUNT(*) FROM stock_movements WHERE reference = ?', ['DWV-' . $variant]),
            'reservedTotal' => (int) $schema->db->fetchValue('SELECT COALESCE(SUM(reserved), 0) FROM stock_levels'),
        ];
    } finally {
        $schema->drop();
        $world->drop();
    }
}
$report['probes']['business-validation-failure'] = $validation;

// 4. Flush-time failure: duplicate order reference inside the flush transaction.
$duplicate = [];
foreach (['d1', 'd2', 'd4', 'd5', 'd6'] as $variant) {
    [$schema, $world, $meter] = seededWorld('dup' . $variant);
    try {
        $schema->pdo->exec("INSERT INTO orders (reference, customer_id, status, total_minor, created_at) VALUES ('DWDUP', 1, 'pending', 0, '2026-01-01 00:00:00+00')");
        $meter->reset();
        $shop = new DoctrineShop($world->em, $world->connection);
        $error = null;
        try {
            $shop->placeOrder($variant, 'DWDUP', 1, [$probeLines[0]]);
        } catch (\Throwable $caught) {
            $error = get_class($caught);
        }
        $duplicate[$variant] = [
            'error' => $error,
            'emOpen' => $world->em->isOpen(),
            'control' => $meter->export(),
            'reservedTotal' => (int) $schema->db->fetchValue('SELECT COALESCE(SUM(reserved), 0) FROM stock_levels'),
            'duplicateOrders' => (int) $schema->db->fetchValue("SELECT COUNT(*) FROM orders WHERE reference = 'DWDUP'"),
        ];
    } finally {
        $schema->drop();
        $world->drop();
    }
}
$report['probes']['flush-time-duplicate-reference'] = $duplicate;

// 5. Deterministic lost-update probe: two independent EntityManagers serialize the race.
[$schema, $worldA] = seededWorld('race');
[$worldB] = DoctrineWorld::connect($schema->schema);
try {
    $key = ['productId' => 1, 'warehouseId' => 1];
    $before = (int) $schema->db->fetchValue('SELECT reserved FROM stock_levels WHERE product_id = 1 AND warehouse_id = 1');
    $stockA = $worldA->em->find(StockLevel::class, $key);
    $stockB = $worldB->em->find(StockLevel::class, $key);
    $successes = 0;
    if ($stockA instanceof StockLevel && $stockA->onHand - $stockA->reserved >= 1) {
        $stockA->reserved += 1;
        $worldA->em->flush();
        $successes++;
    }
    if ($stockB instanceof StockLevel && $stockB->onHand - $stockB->reserved >= 1) {
        // stockB is the stale pre-flush snapshot held by the second EntityManager.
        $stockB->reserved += 1;
        $worldB->em->flush();
        $successes++;
    }
    $after = (int) $schema->db->fetchValue('SELECT reserved FROM stock_levels WHERE product_id = 1 AND warehouse_id = 1');
    $report['probes']['naive-lost-update'] = [
        'reservedBefore' => $before,
        'reportedSuccesses' => $successes,
        'reservedAfter' => $after,
        'lostReservation' => $after < $before + $successes,
    ];

    // Conditional-write variant of the same serialized scenario: each guarded
    // update re-reads the committed row, so both units are accounted.
    $shop = new DoctrineShop($worldA->em, $worldA->connection);
    $before = (int) $schema->db->fetchValue('SELECT reserved FROM stock_levels WHERE product_id = 1 AND warehouse_id = 1');
    $worldA->connection->executeStatement('UPDATE stock_levels SET reserved = reserved + 1 WHERE product_id = 1 AND warehouse_id = 1 AND on_hand - reserved >= 1');
    $worldA->connection->executeStatement('UPDATE stock_levels SET reserved = reserved + 1 WHERE product_id = 1 AND warehouse_id = 1 AND on_hand - reserved >= 1');
    $after = (int) $schema->db->fetchValue('SELECT reserved FROM stock_levels WHERE product_id = 1 AND warehouse_id = 1');
    $report['probes']['conditional-accounting'] = [
        'reservedBefore' => $before,
        'reportedSuccesses' => 2,
        'reservedAfter' => $after,
        'lostReservation' => $after < $before + 2,
    ];
} finally {
    $schema->drop();
}

$report['wallMs'] = round((microtime(true) - $started) * 1000, 1);
$report['environment'] = [
    'php' => PHP_VERSION,
    'doctrineOrm' => \Composer\InstalledVersions::getVersion('doctrine/orm'),
    'doctrineDbal' => \Composer\InstalledVersions::getVersion('doctrine/dbal'),
];

@mkdir(dirname($out), 0777, true);
file_put_contents($out, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDOUT, 'doctrine-uow correctness written to ' . $out . PHP_EOL);
