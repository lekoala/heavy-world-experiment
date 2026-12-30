<?php

declare(strict_types=1);

/**
 * Moving World isolated worker.
 *
 * Every invocation runs in a fresh PHP process so the code loaded from the
 * revision workspace cannot contaminate the orchestrator or a later revision.
 * The worker owns exactly one operation: construct, restore, or establish
 * ground truth. Canonicalization is deliberately outside the measured workflow.
 */

use HeavyWorld\Domain\CustomerRegistry;
use HeavyWorld\Domain\Inventory;
use HeavyWorld\Domain\OrderService;
use HeavyWorld\Domain\ProductCatalog;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\Infra\MeteredPdo;
use HeavyWorld\Infra\NestedTransactionBoundary;
use HeavyWorld\Infra\SqlMetrics;
use Kaly\Db\Database;
use Kaly\Db\TransactionManager;

$options = getopt('', ['action:', 'tree:', 'schema:', 'profile:', 'canonical:', 'out:']);
foreach (['action', 'tree', 'schema', 'profile', 'canonical', 'out'] as $required) {
    if (!isset($options[$required]) || !is_string($options[$required]) || $options[$required] === '') {
        fwrite(STDERR, "Missing required option --{$required}\n");
        exit(2);
    }
}

$action = (string) $options['action'];
$tree = realpath((string) $options['tree']);
$schema = (string) $options['schema'];
$profileName = (string) $options['profile'];
$canonicalOut = (string) $options['canonical'];
$out = (string) $options['out'];

if (!in_array($action, ['build', 'restore', 'ground'], true)) {
    fwrite(STDERR, "Unknown action {$action}\n");
    exit(2);
}
if ($tree === false || !is_file($tree . '/vendor/autoload.php')) {
    fwrite(STDERR, "Invalid revision workspace\n");
    exit(2);
}
if (!preg_match('/^[a-z0-9_]+$/', $schema)) {
    fwrite(STDERR, "Invalid schema name\n");
    exit(2);
}

require $tree . '/vendor/autoload.php';

/** @var list<string> */
const MUTABLE_TABLES = [
    'categories',
    'products',
    'warehouses',
    'stock_levels',
    'customers',
    'orders',
    'order_lines',
    'stock_movements',
    'payments',
];

/** @var list<string> */
const DELETE_ORDER = [
    'payments',
    'stock_movements',
    'order_lines',
    'stock_levels',
    'orders',
    'customers',
    'products',
    'warehouses',
    'categories',
];

/** @var list<string> */
const INSERT_ORDER = [
    'categories',
    'products',
    'warehouses',
    'stock_levels',
    'customers',
    'orders',
    'order_lines',
    'stock_movements',
    'payments',
];

function adminPdo(): PDO
{
    return new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

/** @return array{db:Database,transactions:TransactionManager,metrics:SqlMetrics,pdo:PDO} */
function connectSchema(string $schema): array
{
    $metrics = new SqlMetrics();
    $metrics->connectionCount++;
    $pdo = new MeteredPdo(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        $metrics,
    );
    $pdo->exec('SET search_path TO ' . $schema);
    $db = new Database($pdo, observer: static function (\Kaly\Db\QueryEvent $event) use ($metrics): void {
        $metrics->observe($event);
    });
    return ['db' => $db, 'transactions' => new TransactionManager($db), 'metrics' => $metrics, 'pdo' => $pdo];
}

function cpuTimeMicros(): int
{
    $usage = getrusage();
    return ((int) $usage['ru_utime.tv_sec'] + (int) $usage['ru_stime.tv_sec']) * 1_000_000
        + (int) $usage['ru_utime.tv_usec']
        + (int) $usage['ru_stime.tv_usec'];
}

function profile(string $name): WorldProfile
{
    return match ($name) {
        'probe' => WorldProfile::probe(),
        'small' => WorldProfile::small(),
        'standard' => WorldProfile::standard(),
        'heavy' => WorldProfile::heavy(),
        default => throw new RuntimeException('Unknown profile: ' . $name),
    };
}

/** @return array{catalog:ProductCatalog,customers:CustomerRegistry,inventory:Inventory,orders:OrderService} */
function services(Database $db, TransactionManager $transactions): array
{
    $boundary = new NestedTransactionBoundary($transactions);
    $inventory = new Inventory($db, $boundary);
    return [
        'catalog' => new ProductCatalog($db, $boundary),
        'customers' => new CustomerRegistry($db, $boundary),
        'inventory' => $inventory,
        'orders' => new OrderService($db, $boundary, $inventory),
    ];
}

function recreateSchema(string $schema): void
{
    $admin = adminPdo();
    $admin->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
    $admin->exec('CREATE SCHEMA ' . $schema);
}

function dropSchema(string $schema): void
{
    adminPdo()->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
}

function seedWorld(Database $db, TransactionManager $transactions, WorldProfile $profile): void
{
    $instances = services($db, $transactions);
    $seeder = new WorldSeeder(
        $instances['catalog'],
        $instances['customers'],
        $instances['inventory'],
        $instances['orders'],
    );
    $seeder->seed($profile);
}

function quoteIdent(string $identifier): string
{
    return '"' . str_replace('"', '""', $identifier) . '"';
}

function captureSnapshot(Database $db): void
{
    $db->execute(
        'CREATE TABLE mw_reference_sequences (
            sequence_name TEXT PRIMARY KEY,
            last_value BIGINT NOT NULL,
            is_called BOOLEAN NOT NULL,
            increment_by BIGINT NOT NULL,
            restart_value BIGINT NOT NULL
        )',
    );
    foreach (MUTABLE_TABLES as $table) {
        $db->execute('CREATE TABLE mwref_' . $table . ' AS TABLE ' . $table);
    }
    $sequences = $db->fetchAll(
        "SELECT sequencename, increment_by FROM pg_sequences WHERE schemaname = current_schema() AND sequencename LIKE '%_id_seq' ORDER BY sequencename",
    );
    foreach ($sequences as $sequenceRow) {
        $sequence = (string) $sequenceRow['sequencename'];
        if (!preg_match('/^[a-z0-9_]+$/', $sequence)) {
            throw new RuntimeException('Invalid sequence name in PostgreSQL catalog');
        }
        $state = $db->fetchOne('SELECT last_value, is_called FROM ' . quoteIdent($sequence));
        if ($state === null) {
            throw new RuntimeException('Cannot read sequence state: ' . $sequence);
        }
        $lastValue = (int) $state['last_value'];
        $isCalled = (bool) $state['is_called'];
        $incrementBy = (int) $sequenceRow['increment_by'];
        $restartValue = $isCalled ? $lastValue + $incrementBy : $lastValue;
        $db->execute(
            'INSERT INTO mw_reference_sequences (sequence_name, last_value, is_called, increment_by, restart_value) VALUES (?, ?, ?, ?, ?)',
            [$sequence, $lastValue, $isCalled, $incrementBy, $restartValue],
        );
    }
}

function restoreReferenceRows(Database $db, TransactionManager $transactions): void
{
    $transactions->begin();
    try {
        foreach (DELETE_ORDER as $table) {
            $db->execute('DELETE FROM ' . $table);
        }
        foreach (INSERT_ORDER as $table) {
            $db->execute('INSERT INTO ' . $table . ' OVERRIDING SYSTEM VALUE SELECT * FROM mwref_' . $table);
        }
        $sequences = $db->fetchAll('SELECT sequence_name, restart_value FROM mw_reference_sequences ORDER BY sequence_name');
        foreach ($sequences as $row) {
            $sequence = (string) $row['sequence_name'];
            if (!preg_match('/^[a-z0-9_]+$/', $sequence)) {
                throw new RuntimeException('Invalid sequence name in reference state');
            }
            $db->execute('ALTER SEQUENCE ' . quoteIdent($sequence) . ' RESTART WITH ' . (int) $row['restart_value']);
        }
        assertMatchesReference($db);
        $transactions->commit();
    } catch (Throwable $error) {
        if ($transactions->depth() > 0) {
            $transactions->rollBack();
        }
        throw $error;
    }
}

function assertMatchesReference(Database $db): void
{
    foreach (MUTABLE_TABLES as $table) {
        $difference = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM (
                (SELECT * FROM ' . $table . ' EXCEPT SELECT * FROM mwref_' . $table . ')
                UNION ALL
                (SELECT * FROM mwref_' . $table . ' EXCEPT SELECT * FROM ' . $table . ')
            ) AS restoration_difference',
        );
        if ($difference !== 0) {
            throw new RuntimeException('Restoration content mismatch for ' . $table);
        }
    }
    $invalid = (int) $db->fetchValue('SELECT COUNT(*) FROM stock_levels WHERE reserved < 0 OR reserved > on_hand');
    if ($invalid !== 0) {
        throw new RuntimeException('Restoration violated stock invariants');
    }
}

function canonicalize(string $schema, string $canonicalOut): array
{
    $pdo = adminPdo();
    $pdo->exec('SET search_path TO ' . $schema);
    $payload = ['shape' => [], 'rows' => [], 'sequences' => []];
    $rowCounts = [];
    foreach (MUTABLE_TABLES as $table) {
        $columnStatement = $pdo->prepare(
            'SELECT column_name, data_type, is_nullable, column_default, is_identity, identity_generation
             FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ?
             ORDER BY ordinal_position',
        );
        $columnStatement->execute([$table]);
        $columns = $columnStatement->fetchAll(PDO::FETCH_ASSOC);
        if ($columns === []) {
            throw new RuntimeException('Canonical table is missing: ' . $table);
        }
        $constraintStatement = $pdo->prepare(
            'SELECT conname, contype, pg_get_constraintdef(pg_constraint.oid) AS definition
             FROM pg_constraint
             WHERE connamespace = current_schema()::regnamespace AND conrelid = ?::regclass
             ORDER BY conname',
        );
        $constraintStatement->execute([$table]);
        $constraints = $constraintStatement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($constraints as &$constraint) {
            $constraint['definition'] = str_replace($schema . '.', '<schema>.', (string) $constraint['definition']);
        }
        unset($constraint);
        $indexStatement = $pdo->prepare(
            'SELECT indexname, indexdef
             FROM pg_indexes
             WHERE schemaname = current_schema() AND tablename = ?
             ORDER BY indexname',
        );
        $indexStatement->execute([$table]);
        $indexes = $indexStatement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($indexes as &$index) {
            $index['indexdef'] = str_replace($schema . '.', '<schema>.', (string) $index['indexdef']);
        }
        unset($index);
        $payload['shape'][$table] = [
            'columns' => $columns,
            'constraints' => $constraints,
            'indexes' => $indexes,
        ];
        $names = array_map(static fn (array $column): string => (string) $column['column_name'], $columns);
        $orderColumns = $table === 'stock_levels' ? array_slice($names, 0, 2) : array_slice($names, 0, 1);
        $orderSql = implode(', ', array_map('quoteIdent', $orderColumns));
        $rows = $pdo->query('SELECT * FROM ' . quoteIdent($table) . ' ORDER BY ' . $orderSql)->fetchAll(PDO::FETCH_ASSOC);
        $payload['rows'][$table] = $rows;
        $rowCounts[$table] = count($rows);
    }
    $sequenceRows = $pdo->query(
        "SELECT sequencename, increment_by
         FROM pg_sequences
         WHERE schemaname = current_schema() AND sequencename LIKE '%_id_seq'
         ORDER BY sequencename",
    )->fetchAll(PDO::FETCH_ASSOC);
    $sequences = [];
    foreach ($sequenceRows as $sequenceRow) {
        $sequence = (string) $sequenceRow['sequencename'];
        $state = $pdo->query('SELECT last_value, is_called FROM ' . quoteIdent($sequence))->fetch(PDO::FETCH_ASSOC);
        $lastValue = (int) ($state['last_value'] ?? 0);
        $isCalled = (bool) ($state['is_called'] ?? false);
        $incrementBy = (int) $sequenceRow['increment_by'];
        $sequences[] = [
            'sequencename' => $sequence,
            'next_value' => $isCalled ? $lastValue + $incrementBy : $lastValue,
        ];
    }
    $payload['sequences'] = $sequences;
    $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $directory = dirname($canonicalOut);
    if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create canonical directory');
    }
    file_put_contents($canonicalOut, $json . "\n");
    return [
        'sha256' => hash('sha256', $json),
        'bytes' => strlen($json),
        'rowCounts' => $rowCounts,
        'path' => $canonicalOut,
    ];
}

/** @param array{catalog:ProductCatalog,customers:CustomerRegistry,inventory:Inventory,orders:OrderService} $services */
function validateBusinessScenario(Database $db, array $services): void
{
    $invalidTotals = (int) $db->fetchValue(
        'SELECT COUNT(*) FROM orders o
         WHERE o.total_minor <> COALESCE((
             SELECT SUM(ol.quantity * ol.unit_price_minor)
             FROM order_lines ol WHERE ol.order_id = o.id
         ), 0)',
    );
    if ($invalidTotals !== 0) {
        throw new RuntimeException('Order total invariant violated before validation');
    }
    $invalidStock = (int) $db->fetchValue('SELECT COUNT(*) FROM stock_levels WHERE reserved < 0 OR reserved > on_hand');
    if ($invalidStock !== 0) {
        throw new RuntimeException('Stock invariant violated before validation');
    }

    $product = $services['catalog']->productBySku('sku-00000');
    $warehouse = $db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
    $customer = $db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00000@example.test']);
    if ($warehouse === null || $customer === null) {
        throw new RuntimeException('Validation fixture anchors are missing');
    }
    $productId = (int) $product['id'];
    $warehouseId = (int) $warehouse['id'];
    $customerId = (int) $customer['id'];
    $before = $services['inventory']->available($productId, $warehouseId);
    $orderId = $services['orders']->placeOrder('mw-validation', $customerId, [[
        'productId' => $productId,
        'warehouseId' => $warehouseId,
        'quantity' => 1,
    ]]);
    $order = $services['orders']->orderByReference('mw-validation');
    if ((int) $order['id'] !== $orderId || (int) $order['total_minor'] <= 0) {
        throw new RuntimeException('Validation order was not created with its total');
    }
    $services['orders']->cancelOrder($orderId);
    if ($services['inventory']->available($productId, $warehouseId) !== $before) {
        throw new RuntimeException('Validation cancellation did not restore available stock');
    }
}

$started = microtime(true);
$cpuStarted = cpuTimeMicros();
$result = [
    'action' => $action,
    'schema' => $schema,
    'profile' => $profileName,
    'ok' => false,
];

try {
    if ($action === 'build' || $action === 'ground') {
        recreateSchema($schema);
        $schemaReadyMs = (microtime(true) - $started) * 1000;
        $connection = connectSchema($schema);
        $connection['db']->executeFile($tree . '/schema.sql');
        $installMs = (microtime(true) - $started) * 1000 - $schemaReadyMs;

        $seedStart = microtime(true);
        $connection['metrics']->phase = 'seed';
        seedWorld($connection['db'], $connection['transactions'], profile($profileName));
        $connection['metrics']->phase = 'setup';
        $seedMs = (microtime(true) - $seedStart) * 1000;

        $snapshotStart = microtime(true);
        $connection['metrics']->phase = 'test';
        $snapshotSqlBefore = $connection['metrics']->testSqlCount;
        captureSnapshot($connection['db']);
        $snapshotSqlCount = $connection['metrics']->testSqlCount - $snapshotSqlBefore;
        $connection['metrics']->phase = 'setup';
        $snapshotMs = (microtime(true) - $snapshotStart) * 1000;

        $constructionMs = (microtime(true) - $started) * 1000;
        $constructionCpuMs = (cpuTimeMicros() - $cpuStarted) / 1000;
        $canonical = canonicalize($schema, $canonicalOut);
        $result += [
            'schemaMs' => round($schemaReadyMs + $installMs, 3),
            'constructionMs' => round($constructionMs, 3),
            'constructionCpuMs' => round($constructionCpuMs, 3),
            'seedMs' => round($seedMs, 3),
            'snapshotMs' => round($snapshotMs, 3),
            'seedSqlCount' => $connection['metrics']->seedSqlCount,
            'transactionSqlCount' => $connection['metrics']->transactionSqlCount,
            'snapshotSqlCount' => $snapshotSqlCount,
            'canonical' => $canonical,
        ];

        if ($action === 'ground') {
            dropSchema($schema);
        } else {
            $validationStart = microtime(true);
            $validationCpuStart = cpuTimeMicros();
            $result['validationAttempted'] = true;
            $connection['metrics']->phase = 'test';
            $validationSqlBefore = $connection['metrics']->testSqlCount;
            validateBusinessScenario($connection['db'], services($connection['db'], $connection['transactions']));
            $result['validationSqlCount'] = $connection['metrics']->testSqlCount - $validationSqlBefore;
            $result['validationMs'] = round((microtime(true) - $validationStart) * 1000, 3);
            $result['validationCpuMs'] = round((cpuTimeMicros() - $validationCpuStart) / 1000, 3);
            $connection['metrics']->phase = 'setup';
        }
    } else {
        $connection = connectSchema($schema);
        $restoreStart = microtime(true);
        $restoreCpuStart = cpuTimeMicros();
        $connection['metrics']->phase = 'test';
        $restoreSqlBefore = $connection['metrics']->testSqlCount;
        restoreReferenceRows($connection['db'], $connection['transactions']);
        $restorationSqlCount = $connection['metrics']->testSqlCount - $restoreSqlBefore;
        $restorationTransactionSqlCount = $connection['metrics']->transactionSqlCount;
        $restorationMs = (microtime(true) - $restoreStart) * 1000;
        $restorationCpuMs = (cpuTimeMicros() - $restoreCpuStart) / 1000;

        $canonical = canonicalize($schema, $canonicalOut);
        $validationStart = microtime(true);
        $validationCpuStart = cpuTimeMicros();
        $result['validationAttempted'] = true;
        $validationSqlBefore = $connection['metrics']->testSqlCount;
        validateBusinessScenario($connection['db'], services($connection['db'], $connection['transactions']));
        $validationSqlCount = $connection['metrics']->testSqlCount - $validationSqlBefore;
        $validationMs = (microtime(true) - $validationStart) * 1000;
        $validationCpuMs = (cpuTimeMicros() - $validationCpuStart) / 1000;
        $connection['metrics']->phase = 'setup';

        $result += [
            'restorationMs' => round($restorationMs, 3),
            'restorationCpuMs' => round($restorationCpuMs, 3),
            'restorationSqlCount' => $restorationSqlCount,
            'transactionSqlCount' => $restorationTransactionSqlCount,
            'validationMs' => round($validationMs, 3),
            'validationCpuMs' => round($validationCpuMs, 3),
            'validationSqlCount' => $validationSqlCount,
            'canonical' => $canonical,
        ];
    }
    $result['ok'] = true;
} catch (Throwable $error) {
    $result['error'] = $error->getMessage();
    $result['errorType'] = $error::class;
}
$result['workerWallMs'] = round((microtime(true) - $started) * 1000, 3);

$directory = dirname($out);
if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
    fwrite(STDERR, "Cannot create output directory\n");
    exit(2);
}
file_put_contents($out, json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
if (!$result['ok']) {
    fwrite(STDERR, (string) $result['error'] . "\n");
    exit(1);
}
echo json_encode(['ok' => true, 'action' => $action, 'schema' => $schema], JSON_UNESCAPED_SLASHES) . "\n";
