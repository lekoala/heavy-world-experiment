<?php

declare(strict_types=1);

/**
 * Read-side companion to C4 (reviewer extension): PostgreSQL generic versus
 * custom plans under different parameter selectivity. A prepared statement
 * executed repeatedly starts with custom plans (planned per execution with
 * the actual parameter) and switches to a generic plan when the planner
 * judges it competitive. The plan choice can invert with parameter
 * selectivity — and a reused statement may silently plan for the average
 * case while serving the extreme.
 *
 * Method: a skewed products table (category 1 holds ~95% of rows, rare
 * categories a handful each), SQL-level PREPARE, then EXPLAIN EXECUTE per
 * execution number and parameter selectivity. Evidence: plan node type per
 * execution. Structural, not timing.
 *
 * Usage: php bin/plan-selectivity.php [--rows=20000] [--executions=12] [--out=path]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$options = getopt('', ['rows::', 'executions::', 'out::']);
$rowCount = (int) ($options['rows'] ?? 20000);
$executions = (int) ($options['executions'] ?? 12);
$out = $options['out'] ?? $root . '/benchmarks/results/plan-selectivity.json';

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$schema = 'plansel_' . bin2hex(random_bytes(3));
$pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
$pdo->exec("CREATE SCHEMA $schema");
$pdo->exec("CREATE TABLE $schema.products (id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, category_id INT NOT NULL, price_minor INT NOT NULL)");
// Skewed distribution: category 1 = 95%, categories 2..21 share the remaining 5%.
$common = (int) ($rowCount * 0.95);
$remaining = $rowCount - $common;
$pdo->exec("INSERT INTO $schema.products (category_id, price_minor)
    SELECT 1, (random() * 1000)::int FROM generate_series(1, $common)");
$pdo->exec("INSERT INTO $schema.products (category_id, price_minor)
    SELECT 2 + (g % 20), (random() * 1000)::int FROM generate_series(1, $remaining) g");
$pdo->exec("CREATE INDEX idx_products_cat ON $schema.products (category_id)");
$pdo->exec("ANALYZE $schema.products");

/**
 * @return array{node:string, rows:int}
 */
$explain = static function (PDO $pdo, string $stmtName, int $category) use ($schema): array {
    $rows = $pdo->query("EXPLAIN EXECUTE $stmtName($category)")->fetchAll(PDO::FETCH_COLUMN);
    $plan = implode(' ', array_map('strval', $rows));
    $node = str_contains($plan, 'Index Scan') || str_contains($plan, 'Index Only Scan') ? 'index'
        : (str_contains($plan, 'Bitmap') ? 'bitmap' : 'seqscan');
    return ['node' => $node, 'rows' => 0];
};

$results = [];
// One PREPARE per selectivity probe, executed repeatedly with the SAME
// parameter: the generic-plan transition is observable per execution number.
foreach (['common' => 1, 'rare' => 7] as $label => $category) {
    $stmtName = 'probe_' . $label;
    $pdo->exec("PREPARE $stmtName AS SELECT count(*) FROM $schema.products WHERE category_id = \$1");
    $sequence = [];
    for ($i = 1; $i <= $executions; $i++) {
        // Actually execute first (plan selection happens at execution), then explain.
        $pdo->query("EXECUTE $stmtName($category)")->fetchColumn();
        $explainRows = $pdo->query("EXPLAIN EXECUTE $stmtName($category)")->fetchAll(PDO::FETCH_COLUMN);
        $plan = implode(' | ', array_map('strval', array_slice($explainRows, 0, 2)));
        $node = str_contains($plan, 'Index Scan') || str_contains($plan, 'Index Only Scan') ? 'index'
            : (str_contains($plan, 'Bitmap') ? 'bitmap' : 'seqscan');
        $sequence[] = ['execution' => $i, 'node' => $node, 'planHead' => substr($explainRows[0], 0, 120)];
    }
    // Compare with EXPLAIN of an unplanned literal query — the custom equivalent.
    $literal = $pdo->query("EXPLAIN SELECT count(*) FROM $schema.products WHERE category_id = $category")->fetchAll(PDO::FETCH_COLUMN);
    $results[$label] = [
        'category' => $category,
        'sequence' => $sequence,
        'literalPlanHead' => substr((string) $literal[0], 0, 120),
    ];
    $pdo->exec("DEALLOCATE $stmtName");
}

// Cross-check: generic-plan cost model. With plan_cache_mode=force_generic_plan,
// the first execution is already generic — the transition evidence above is
// compared against this forced behavior.
foreach (['common' => 1, 'rare' => 7] as $label => $category) {
    $pdo->exec('SET plan_cache_mode = force_generic_plan');
    $stmtName = 'forced_' . $label;
    $pdo->exec("PREPARE $stmtName AS SELECT count(*) FROM $schema.products WHERE category_id = \$1");
    $pdo->query("EXECUTE $stmtName($category)")->fetchColumn();
    $explainRows = $pdo->query("EXPLAIN EXECUTE $stmtName($category)")->fetchAll(PDO::FETCH_COLUMN);
    $plan = implode(' | ', array_map('strval', array_slice($explainRows, 0, 2)));
    $node = str_contains($plan, 'Index Scan') || str_contains($plan, 'Index Only Scan') ? 'index'
        : (str_contains($plan, 'Bitmap') ? 'bitmap' : 'seqscan');
    $results[$label]['forcedGenericNode'] = $node;
    $results[$label]['forcedGenericPlanHead'] = substr((string) $explainRows[0], 0, 120);
    $pdo->exec("DEALLOCATE $stmtName");
    $pdo->exec('RESET plan_cache_mode');
}

$pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");

$artifact = [
    'suite' => 'plan-selectivity',
    'php' => PHP_VERSION,
    'postgres' => (string) $pdo->query('SHOW server_version')->fetchColumn(),
    'rows' => $rowCount,
    'skew' => 'category 1 = 95% of rows; categories 2..21 share 5%',
    'executionsPerProbe' => $executions,
    'results' => $results,
];
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'wrote ' . $out . "\n";
foreach ($results as $label => $r) {
    $nodes = array_map(static fn(array $s): string => $s['node'][0], $r['sequence']);
    echo "$label: " . implode('', $nodes) . ' (i=index,b=bitmap,s=seqscan) forced=' . $r['forcedGenericNode'] . "\n";
}
