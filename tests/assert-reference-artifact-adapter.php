<?php

declare(strict_types=1);

/**
 * Focused contract check for the P4 artifact-validation adapter.
 *
 * It builds a Moving World reference artifact, restores it through the
 * SharedWorld environment hook instead of seeding, verifies copied rows and
 * logical sequence positions, then exercises one service-level order/cancel
 * scenario inside the restored worker world.
 */

use HeavyWorld\Infra\SharedWorld;
use HeavyWorld\Infra\WorldCase;
use HeavyWorld\Infra\WorldSchema;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\WorkerContext;

require dirname(__DIR__) . '/vendor/autoload.php';

/** @param list<string> $command */
function adapterRunProcess(array $command): array
{
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start process: ' . implode(' ', $command));
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    return [
        'exitCode' => $exitCode,
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
}

function adapterAdminPdo(): PDO
{
    return new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function adapterQuote(string $identifier): string
{
    return '"' . str_replace('"', '""', $identifier) . '"';
}

function adapterRemoveTree(string $path): void
{
    if (is_dir($path)) {
        adapterRunProcess(['rm', '-rf', '--', $path]);
    }
}

$root = dirname(__DIR__);
$run = 'ra' . bin2hex(random_bytes(4));
$artifactSchema = 'ra_' . $run . '_artifact';
$runtime = $root . '/runtime/reference-artifact-adapter/' . $run;
$failures = [];

try {
    if (!mkdir($runtime, 0777, true) && !is_dir($runtime)) {
        throw new RuntimeException('Cannot create adapter test runtime');
    }
    $build = adapterRunProcess([
        'php',
        $root . '/experiments/moving-world/worker.php',
        '--action=build',
        '--tree=' . $root,
        '--schema=' . $artifactSchema,
        '--profile=small',
        '--canonical=' . $runtime . '/canonical.json',
        '--out=' . $runtime . '/worker-result.json',
    ]);
    if ($build['exitCode'] !== 0) {
        throw new RuntimeException('reference artifact construction failed: ' . $build['stderr']);
    }

    putenv('HEAVY_WORLD_REFERENCE_ARTIFACT_SCHEMA=' . $artifactSchema);
    putenv('HEAVY_WORLD_STRATEGY=c');
    putenv('HEAVY_WORLD_PROFILE=small');
    $context = new WorkerContext(new RunContext($run, 'reference-artifact-adapter', 1), 1, (int) getmypid());
    $workerSchema = WorldSchema::prepare($context);
    $workerSchemaName = $workerSchema->schema;
    // Simulate additive schema evolution in the validation tree: restoration
    // must use the explicit column intersection instead of SELECT *.
    $workerSchema->db->execute('ALTER TABLE products ADD COLUMN description TEXT');
    $shared = SharedWorld::prepare($workerSchema, $context);

    $tables = [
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
    foreach ($tables as $table) {
        $targetColumns = array_map(
            static fn (array $row): string => (string) $row['column_name'],
            $workerSchema->db->fetchAll(
                'SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position',
                [$workerSchemaName, $table],
            ),
        );
        $sourceColumns = array_map(
            static fn (array $row): string => (string) $row['column_name'],
            $workerSchema->db->fetchAll(
                'SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position',
                [$artifactSchema, 'mwref_' . $table],
            ),
        );
        $sourceByName = array_fill_keys($sourceColumns, true);
        $common = array_values(array_filter($targetColumns, static fn (string $column): bool => isset($sourceByName[$column])));
        $columnSql = implode(', ', array_map(adapterQuote(...), $common));
        $targetSelect = 'SELECT ' . $columnSql . ' FROM ' . adapterQuote($workerSchemaName) . '.' . adapterQuote($table);
        $sourceSelect = 'SELECT ' . $columnSql . ' FROM ' . adapterQuote($artifactSchema) . '.' . adapterQuote('mwref_' . $table);
        $difference = (int) $workerSchema->db->fetchValue(
            'SELECT COUNT(*) FROM (
                (' . $targetSelect . ' EXCEPT ' . $sourceSelect . ')
                UNION ALL
                (' . $sourceSelect . ' EXCEPT ' . $targetSelect . ')
            ) AS adapter_difference',
        );
        if ($difference !== 0) {
            $failures[] = 'restored rows differ for ' . $table . ': ' . $difference;
        }
    }
    $nonNullDescriptions = (int) $workerSchema->db->fetchValue(
        'SELECT COUNT(*) FROM ' . adapterQuote($workerSchemaName) . '.products WHERE description IS NOT NULL',
    );
    if ($nonNullDescriptions !== 0) {
        $failures[] = 'additive worker column was populated by artifact restoration';
    }

    $artifactSequences = $workerSchema->db->fetchAll(
        'SELECT sequence_name, restart_value FROM ' . adapterQuote($artifactSchema) . '.mw_reference_sequences ORDER BY sequence_name',
    );
    foreach ($artifactSequences as $artifactSequence) {
        $sequence = (string) $artifactSequence['sequence_name'];
        $metadata = $workerSchema->db->fetchOne(
            'SELECT increment_by FROM pg_sequences WHERE schemaname = ? AND sequencename = ?',
            [$workerSchemaName, $sequence],
        );
        $state = $workerSchema->db->fetchOne(
            'SELECT last_value, is_called FROM ' . adapterQuote($workerSchemaName) . '.' . adapterQuote($sequence),
        );
        if ($metadata === null || $state === null) {
            $failures[] = 'restored sequence is missing: ' . $sequence;
            continue;
        }
        $nextValue = (bool) $state['is_called']
            ? (int) $state['last_value'] + (int) $metadata['increment_by']
            : (int) $state['last_value'];
        if ($nextValue !== (int) $artifactSequence['restart_value']) {
            $failures[] = 'logical sequence position differs for ' . $sequence;
        }
    }

    $case = WorldCase::open($shared);
    $product = $case->catalog->productBySku('sku-00000');
    $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
    $customer = $case->db->fetchOne('SELECT id FROM customers WHERE email = ?', ['customer-00000@example.test']);
    if ($warehouse === null || $customer === null) {
        $failures[] = 'restored fixture anchors are missing';
    } else {
        $before = $case->inventory->available((int) $product['id'], (int) $warehouse['id']);
        $orderId = $case->orders->placeOrder('adapter-validation-order', (int) $customer['id'], [[
            'productId' => (int) $product['id'],
            'warehouseId' => (int) $warehouse['id'],
            'quantity' => 1,
        ]]);
        $case->orders->cancelOrder($orderId);
        if ($case->inventory->available((int) $product['id'], (int) $warehouse['id']) !== $before) {
            $failures[] = 'order/cancel scenario did not preserve stock';
        }
    }
    $case->close();
    $shared->release();
    $workerSchema->drop();
} catch (Throwable $error) {
    $failures[] = $error->getMessage();
} finally {
    putenv('HEAVY_WORLD_REFERENCE_ARTIFACT_SCHEMA');
    $admin = adapterAdminPdo();
    $statement = $admin->prepare('SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE ?');
    $statement->execute(['ra_' . $run . '%']);
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $schema) {
        $admin->exec('DROP SCHEMA IF EXISTS ' . adapterQuote((string) $schema) . ' CASCADE');
    }
    $statement = $admin->prepare('SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE ?');
    $statement->execute(['hw_' . strtolower($run) . '%']);
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $schema) {
        $admin->exec('DROP SCHEMA IF EXISTS ' . adapterQuote((string) $schema) . ' CASCADE');
    }
    adapterRemoveTree($runtime);
}

if ($failures !== []) {
    fwrite(STDERR, "FAIL reference-artifact adapter\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "PASS reference-artifact adapter\n";
