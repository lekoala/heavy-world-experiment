<?php

declare(strict_types=1);

use HeavyWorld\QueryPlans\CustomerOrderQueries;
use Kaly\Db\Database;
use Kaly\Db\Postgres\PostgresTableFactory;
use Kaly\Db\Postgres\QueryPlan;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['rows::', 'out::']);
$rows = max(1000, (int) ($options['rows'] ?? 100000));
$out = (string) ($options['out'] ?? 'benchmarks/results/query-plans.json');
$started = microtime(true);

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
$options_pdo = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$admin = new PDO($dsn, $user, $password, $options_pdo);
$schema = 'qp_' . bin2hex(random_bytes(4));
$admin->exec('CREATE SCHEMA ' . $schema);

$artifact = [
    'suite' => 'query-plans',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'php' => PHP_VERSION,
        'postgresql' => $admin->query('SHOW server_version')->fetchColumn(),
        'kalyDb' => Composer\InstalledVersions::getVersion('lekoala/kaly-db'),
    ],
    'protocol' => [
        'rows' => $rows,
        'dataProfile' => 'plan-specific volume profile: bulk-generated orders with skewed customer distribution; NOT the reference world (see experiments/query-plans/README.md)',
        'distribution' => 'customer 2 holds ~40% of orders (low selectivity), customers 3-500 share the rest, customer 1 holds exactly 5 orders (high selectivity)',
        'analyze' => 'ANALYZE runs after generation and after every index configuration change',
    ],
];

try {
    $pdo = new PDO($dsn, $user, $password, $options_pdo);
    $pdo->exec('SET search_path TO ' . $schema);
    $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/schema.sql'));

    // Plan-specific data profile. Volume rows cannot be built through the real
    // services in practical experiment time; they are bulk-generated with
    // correct foreign keys and controlled skew. This is a narrow planner
    // profile, not the reference world.
    $pdo->exec("INSERT INTO customers (email, name) SELECT 'plan-' || g || '@example.com', 'Plan Customer ' || g FROM generate_series(1, 500) g");
    $pdo->exec(
        "INSERT INTO orders (reference, customer_id, status, total_minor, created_at)
         SELECT 'QPR-' || g, CASE WHEN g % 5 < 2 THEN 2 ELSE 3 + (g % 498) END, CASE WHEN g % 3 = 0 THEN 'paid' ELSE 'pending' END, 100,
                '2026-01-01 00:00:00+00'::timestamptz + (g || ' seconds')::interval
         FROM generate_series(1, " . $rows . ") g",
    );
    $pdo->exec("INSERT INTO orders (reference, customer_id, status, total_minor, created_at)
        SELECT 'QPS-' || g, 1, 'pending', 100, '2026-06-01 00:00:00+00'::timestamptz + (g || ' seconds')::interval FROM generate_series(1, 5) g");
    $pdo->exec("INSERT INTO categories (code, name) SELECT 'plan-' || g, 'Plan Category ' || g FROM generate_series(1, 10) g");
    $pdo->exec('ANALYZE orders');
    $pdo->exec('ANALYZE categories');

    $db = new Database($pdo);
    $factory = new PostgresTableFactory($db);
    $queries = new CustomerOrderQueries($db);

    $explain = static function (string $sql, array $params) use ($factory): array {
        $plan = $factory->explain($sql, $params);
        return exportPlan($plan);
    };

    $setConfig = static function (string $config) use ($pdo): void {
        $pdo->exec('DROP INDEX IF EXISTS orders_qp_composite');
        $pdo->exec('DROP INDEX IF EXISTS orders_qp_customer_only');
        if ($config === 'intended') {
            $pdo->exec('CREATE INDEX orders_qp_composite ON orders(customer_id, status, created_at)');
        } elseif ($config === 'inadequate') {
            $pdo->exec('CREATE INDEX orders_qp_customer_only ON orders(customer_id)');
        }
        $pdo->exec('ANALYZE orders');
    };

    $cells = [];
    $cell = static function (string $name, string $config, string $sql, array $params) use (&$cells, $setConfig, $explain): void {
        $setConfig($config);
        $cells[] = ['cell' => $name, 'indexConfig' => $config] + $explain($sql, $params);
    };

    // P3.1 representative query across index configurations (P3.2 controls).
    $cell('history-selective', 'intended', CustomerOrderQueries::HISTORY_SQL, [1, 'pending']);
    $cell('history-selective', 'dropped', CustomerOrderQueries::HISTORY_SQL, [1, 'pending']);
    $cell('history-selective', 'inadequate', CustomerOrderQueries::HISTORY_SQL, [1, 'pending']);
    $cell('history-nonselective', 'intended', CustomerOrderQueries::HISTORY_SQL, [2, 'pending']);

    // Counter-example pair: identical aggregate SQL, distribution-dependent correct plans.
    $cell('aggregate-selective', 'intended', CustomerOrderQueries::STATUS_AGGREGATE_SQL, [1]);
    $cell('aggregate-nonselective', 'intended', CustomerOrderQueries::STATUS_AGGREGATE_SQL, [2]);

    // Small-table evidence: the planner ignores the available primary-key index.
    $cell('categories-tiny', 'dropped', 'SELECT id, name FROM categories WHERE id = ?', [3]);

    $artifact['cells'] = $cells;

    // Execution evidence: the read paths return correct results through the same SQL.
    $artifact['execution'] = [
        'historySelectiveRows' => count($queries->history(1, 'pending')),
        'historyNonselectiveRows' => count($queries->history(2, 'pending')),
        'aggregateSelective' => $queries->statusAggregate(1),
    ];

    // Parameterized-vs-literal comparison probe: verify that the bound-parameter
    // EXPLAIN reflects the same access strategy as the literal SQL, so plan
    // contracts can inspect the application's own parameterized SQL.
    $setConfig('intended');
    $literalHistory = "SELECT id, reference, status, total_minor, created_at FROM orders WHERE customer_id = 1 AND status = 'pending' ORDER BY created_at DESC LIMIT 20";
    $parameterized = $explain(CustomerOrderQueries::HISTORY_SQL, [1, 'pending']);
    $literal = $explain($literalHistory, []);
    $artifact['parameterizedVsLiteral'] = [
        'note' => 'same access pattern, one explained with bound parameters and one with inline literals',
        'parameterized' => ['nodeTypes' => $parameterized['nodeTypes'], 'usesCompositeIndex' => $parameterized['usesCompositeIndex'], 'hasSort' => $parameterized['hasSort'], 'seqScanOrders' => $parameterized['seqScanOrders']],
        'literal' => ['nodeTypes' => $literal['nodeTypes'], 'usesCompositeIndex' => $literal['usesCompositeIndex'], 'hasSort' => $literal['hasSort'], 'seqScanOrders' => $literal['seqScanOrders']],
    ];

    // Functional equivalence per index configuration: the same SQL must return
    // the same results under every configuration, not only after the plan cells.
    $equivalence = [];
    foreach (['intended', 'dropped', 'inadequate'] as $config) {
        $setConfig($config);
        $digest = [];
        $digest['historySelective'] = array_column($queries->history(1, 'pending'), 'reference');
        $digest['historyNonselectiveCount'] = count($queries->history(2, 'pending'));
        $digest['aggregateSelective'] = array_map(
            static fn (array $row): string => ($row['status'] ?? '') . ':' . ($row['n'] ?? '') . ':' . ($row['total_minor_sum'] ?? ''),
            $queries->statusAggregate(1),
        );
        $equivalence[$config] = $digest;
    }
    $artifact['functionalEquivalence'] = [
        'note' => 'same SQL executed under each index configuration; digests must be identical across configurations',
        'perConfig' => $equivalence,
    ];

    // P3.3 diagnostic-only planner override: reported separately, never as
    // evidence of the natural planner decision.
    // For the non-selective aggregate, the natural plan is a sequential scan.
    // Forcing the planner away from it exposes the cost of the index-driven
    // alternative: the comparison is quantitative evidence of WHY the
    // sequential scan is legitimate here. Diagnostic only, reported separately.
    $setConfig('intended');
    $natural = $explain(CustomerOrderQueries::STATUS_AGGREGATE_SQL, [2]);
    $pdo->exec('SET enable_seqscan = off');
    $forced = $explain(CustomerOrderQueries::STATUS_AGGREGATE_SQL, [2]);
    $pdo->exec('RESET enable_seqscan');
    $artifact['plannerOverrideDiagnostic'] = [
        'setting' => 'enable_seqscan=off',
        'cell' => 'aggregate-nonselective',
        'note' => 'diagnostic only: forces the planner away from the natural sequential scan to expose the cost model; NOT evidence that PostgreSQL would naturally choose the forced plan',
        'natural' => $natural,
        'forced' => $forced,
    ];

    // P3.4 optional measured execution on trusted read-only experimental SQL,
    // explicitly separate from the non-executing explain API.
    $analyzeProbe = static function (string $sql, array $params) use ($pdo): array {
        // Trusted experiment-controlled literal SQL only; parameters are
        // integers/enumerated statuses generated by this experiment.
        $st = $pdo->prepare('EXPLAIN (FORMAT JSON, ANALYZE TRUE, BUFFERS TRUE) ' . $sql);
        $st->execute($params);
        $decoded = json_decode((string) $st->fetchColumn(0), true);
        $root = $decoded[0]['Plan'] ?? [];
        $scanNodes = [];
        $collectScan = static function (array $node) use (&$scanNodes, &$collectScan): void {
            $nodeType = $node['Node Type'] ?? '';
            if (str_contains((string) $nodeType, 'Scan')) {
                $scanNodes[] = array_filter([
                    'nodeType' => $nodeType,
                    'relation' => $node['Relation Name'] ?? null,
                    'indexName' => $node['Index Name'] ?? null,
                    'actualRows' => $node['Actual Rows'] ?? null,
                    'actualLoops' => $node['Actual Loops'] ?? null,
                    'rowsRemovedByFilter' => $node['Rows Removed by Filter'] ?? null,
                    'sharedHitBlocks' => $node['Shared Hit Blocks'] ?? null,
                    'sharedReadBlocks' => $node['Shared Read Blocks'] ?? null,
                ], static fn ($value): bool => $value !== null);
            }
            foreach (($node['Plans'] ?? []) as $child) {
                if (is_array($child)) {
                    $collectScan($child);
                }
            }
        };
        $collectScan($root);
        return [
            'nodeType' => $root['Node Type'] ?? null,
            'actualRows' => $root['Actual Rows'] ?? null,
            'actualLoops' => $root['Actual Loops'] ?? null,
            'actualTotalMs' => round((float) ($root['Actual Total Time'] ?? 0), 4),
            'sharedHitBlocks' => $root['Shared Hit Blocks'] ?? null,
            'sharedReadBlocks' => $root['Shared Read Blocks'] ?? null,
            'scanNodes' => $scanNodes,
        ];
    };
    $setConfig('intended');
    $artifact['explainAnalyze'] = [
        'note' => 'separate controlled probe on trusted read-only experimental SQL; application SQL is never automatically executed through EXPLAIN ANALYZE',
        'historySelectiveIntended' => $analyzeProbe(CustomerOrderQueries::HISTORY_SQL, [1, 'pending']),
    ];
    $setConfig('dropped');
    $artifact['explainAnalyze']['historySelectiveDropped'] = $analyzeProbe(CustomerOrderQueries::HISTORY_SQL, [1, 'pending']);
} finally {
    $admin->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
}

$artifact['wallMs'] = round((microtime(true) - $started) * 1000, 1);
@mkdir(dirname($out), 0777, true);
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDOUT, 'query-plans written to ' . $out . PHP_EOL);

/** @return array<string,mixed> */
function exportPlan(QueryPlan $plan): array
{
    $nodes = [];
    foreach ($plan->nodes() as $node) {
        $nodes[] = array_filter([
            'nodeType' => $node['Node Type'] ?? null,
            'relation' => $node['Relation Name'] ?? null,
            'indexName' => $node['Index Name'] ?? null,
            'planRows' => $node['Plan Rows'] ?? null,
            'totalCost' => isset($node['Total Cost']) ? round((float) $node['Total Cost'], 2) : null,
            'sortKey' => $node['Sort Key'] ?? null,
        ], static fn ($value): bool => $value !== null);
    }
    $nodeTypes = array_map(static fn (array $node): ?string => $node['nodeType'] ?? null, $nodes);
    return [
        'nodeTypes' => array_values(array_filter($nodeTypes)),
        'nodes' => $nodes,
        'hasSort' => in_array('Sort', $nodeTypes, true),
        'seqScanOrders' => $plan->hasSequentialScan('orders'),
        'seqScanCategories' => $plan->hasSequentialScan('categories'),
        'usesCompositeIndex' => $plan->usesIndex('orders_qp_composite'),
        'usesCustomerOnlyIndex' => $plan->usesIndex('orders_qp_customer_only'),
        'usesPkey' => $plan->usesIndex('orders_pkey'),
        'estimatedRows' => $plan->estimatedRows(),
        'totalCost' => $plan->totalCost(),
    ];
}
