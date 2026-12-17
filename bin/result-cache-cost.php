<?php

declare(strict_types=1);

/**
 * Result caching (C5): when does caching rendered output beat re-executing
 * the rendering pipeline — measured against a properly optimized uncached
 * reference, with real cross-process persistence. Every request is a fresh
 * child PHP process (the PHP-FPM model); the cache backend is a shared
 * filesystem directory; the catalogue lives in PostgreSQL and mutations are
 * committed writes. A cache hit here is measured across process boundaries —
 * never in-process repetition.
 *
 * Variants: r0naive (file-include execution), r1optimized (loaded-once render
 * functions + prepared view model — the honest reference), r2fragmentCache
 * (targeted invalidation), r3noInvalidation (negative control), r4pageCache
 * (coarse invalidation).
 *
 * Usage: php bin/result-cache-cost.php [--products=100] [--page-size=100] [--requests=8] [--mutation-rate=0,1,10] [--cycles=2] [--out=path]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$options = getopt('', ['products::', 'page-size::', 'requests::', 'mutation-rate::', 'cycles::', 'out::']);
$productCount = (int) ($options['products'] ?? 100);
$pageSize = (int) ($options['page-size'] ?? $productCount);
$requestCount = (int) ($options['requests'] ?? 8);
$mutationRates = array_map('intval', explode(',', $options['mutation-rate'] ?? '0,1,10'));
$cycles = (int) ($options['cycles'] ?? 2);
$out = $options['out'] ?? $root . '/benchmarks/results/result-cache-cost.json';

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$canon = static function (string $html): string {
    return trim((string) preg_replace(['/>\s+</', '/\s+/'], ['><', ' '], $html));
};

/** Ground truth: recompute the expected hash independently from database state. */
$truthHash = static function (PDO $pdo, string $schema, int $pageSize) use ($canon): string {
    $treatRow = static function (array $row): array {
        $priceParts = number_format(((int) $row['price_minor']) / 100, 2, ',', ' ');
        return [
            'nameHtml' => htmlspecialchars((string) $row['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'priceHtml' => preg_replace('/,00$/', ',-', $priceParts) . ' €',
            'dateHtml' => gmdate('Y-m-d H:i', (int) $row['ts']),
            'stockHtml' => (int) $row['stock'] === 0 ? 'épuisé' : ((int) $row['stock'] < 5 ? 'plus que ' . (int) $row['stock'] : (string) $row['stock']),
            'stockClass' => (int) $row['stock'] === 0 ? 'out' : ((int) $row['stock'] < 5 ? 'low' : 'ok'),
        ];
    };
    $card = static function (array $vm, int $id): string {
        return '<div class="card" data-id="' . $id . '"><h3>' . $vm['nameHtml'] . '</h3>'
            . '<span class="price">' . $vm['priceHtml'] . '</span>'
            . '<time>' . $vm['dateHtml'] . '</time>'
            . '<span class="stock ' . $vm['stockClass'] . '">' . $vm['stockHtml'] . '</span></div>';
    };
    $sidebar = '<aside>';
    foreach ($pdo->query("SELECT * FROM $schema.products ORDER BY stock DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $vm = $treatRow($row);
        $sidebar .= '<div class="side">' . $vm['nameHtml'] . ':' . $vm['stockHtml'] . '</div>';
    }
    $sidebar .= '</aside>';
    $cards = '';
    foreach ($pdo->query("SELECT * FROM $schema.products ORDER BY id LIMIT $pageSize")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cards .= $card($treatRow($row), (int) $row['id']);
    }
    return hash('sha256', $canon('<html><body>' . $sidebar . '<main>' . $cards . '</main></body></html>'));
};

$runChild = static function (string $variant, string $schema, string $cacheDir, int $productCount, int $pageSize) use ($root): array {
    $cmd = implode(' ', array_map('escapeshellarg', [
        PHP_BINARY, $root . '/bin/result-cache-request.php', $variant, $schema, $cacheDir, (string) $productCount, (string) $pageSize,
    ]));
    $start = hrtime(true);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    proc_close($proc);
    $wallMs = (hrtime(true) - $start) / 1e6;
    $decoded = json_decode((string) $stdout, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('child failed: ' . $stderr . $stdout);
    }
    $decoded['processWallMs'] = round($wallMs, 3);
    return $decoded;
};

$setupSchema = static function (PDO $pdo, string $schema, int $count): void {
    $pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
    $pdo->exec("CREATE SCHEMA $schema");
    $pdo->exec("CREATE TABLE $schema.products (
        id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
        name TEXT NOT NULL,
        price_minor INTEGER NOT NULL,
        ts BIGINT NOT NULL,
        stock INTEGER NOT NULL,
        version INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("INSERT INTO $schema.products (name, price_minor, ts, stock)
        SELECT 'Produit ' || g || ' «l''artisan» & fils', 1000 + g * 37, 1766000000 + g * 997, (g * 13) % 50
        FROM generate_series(1, $count) g");
};

$variants = ['r0naive', 'r1optimized', 'r2fragmentCache', 'r3noInvalidation', 'r4pageCache'];

$cells = [];
foreach ($mutationRates as $rate) {
    for ($cycle = 0; $cycle < $cycles; $cycle++) {
        foreach ($variants as $variant) {
            $schema = 'rc_' . bin2hex(random_bytes(3));
            $setupSchema($admin, $schema, $productCount);
            $cacheDir = sys_get_temp_dir() . '/rcache-' . bin2hex(random_bytes(4));
            mkdir($cacheDir, 0777, true);

            $requests = [];
            $correctEveryRequest = true;
            $staleObserved = false;
            $totals = ['sqlQueries' => 0, 'cacheHits' => 0, 'cacheMisses' => 0, 'invalidations' => 0, 'entriesInvalidated' => 0, 'fragmentExecutions' => 0, 'treatmentExecutions' => 0, 'cacheReads' => 0, 'cacheWrites' => 0];
            $phaseTotals = ['sqlMs' => 0.0, 'treatmentMs' => 0.0, 'executionMs' => 0.0, 'cacheIoMs' => 0.0];
            $wallTotal = 0.0;
            for ($req = 0; $req < $requestCount; $req++) {
                if ($req > 0 && $rate > 0) {
                    // Committed mutation: update rows, append invalidation events
                    // to the shared log the next request's children consume.
                    $mutatedIds = [];
                    foreach ($admin->query("SELECT id FROM $schema.products ORDER BY id") as $row) {
                        $id = (int) $row['id'];
                        if (($id * 31 + $req * 7) % 100 < $rate) {
                            $mutatedIds[] = $id;
                        }
                    }
                    if ($mutatedIds !== []) {
                        $idList = implode(',', $mutatedIds);
                        $admin->exec("UPDATE $schema.products SET price_minor = price_minor + 11 + $req, name = name || ' (rev$req)', version = version + 1 WHERE id IN ($idList)");
                        file_put_contents($cacheDir . '/mutations.log', $req . ':' . $idList . "\n", FILE_APPEND);
                    }
                }
                $result = $runChild($variant, $schema, $cacheDir, $productCount, $pageSize);
                $wallTotal += $result['processWallMs'];
                foreach ($totals as $k => $_) {
                    $totals[$k] += (int) ($result['counters'][$k] ?? 0);
                }
                foreach ($phaseTotals as $k => $_) {
                    $phaseTotals[$k] += (float) ($result['phase'][$k] ?? 0);
                }
                // Correctness: the child's canonicalized output hash must match
                // ground truth recomputed from current database state.
                $expected = $truthHash($admin, $schema, $pageSize);
                $matches = is_string($result['hash'] ?? null) && hash_equals($expected, (string) $result['hash']);
                if (!$matches) {
                    $correctEveryRequest = false;
                    if ($variant === 'r3noInvalidation' && $rate > 0 && $req > 0) {
                        $staleObserved = true;
                    }
                }
                $requests[] = ['wallMs' => $result['processWallMs'], 'correct' => $matches];
            }
            $cells[] = [
                'variant' => $variant,
                'mutationRate' => $rate,
                'cycle' => $cycle,
                'totalProcessWallMs' => round($wallTotal, 3),
                'counters' => $totals,
                'phaseTotals' => array_map(static fn(float $v): float => round($v, 3), $phaseTotals),
                'correctEveryRequest' => $correctEveryRequest,
                'staleObserved' => $staleObserved,
                'perRequest' => $requests,
            ];
            $admin->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
            exec('rm -rf ' . escapeshellarg($cacheDir));
        }
        echo "rate$rate cycle$cycle done\n";
    }
}

// Aggregate per variant × rate. Every cycle is preserved with its own
// phase totals; medians are computed per phase and over the per-cycle
// phase sums — never by keeping the last cycle's snapshot.
$medianOf = static function (array $values): float {
    sort($values);
    return (float) $values[intdiv(count($values), 2)];
};
$aggregated = [];
foreach ($cells as $cell) {
    $k = $cell['variant'] . '@' . $cell['mutationRate'];
    $agg = &$aggregated[$k];
    $agg['variant'] = $cell['variant'];
    $agg['mutationRate'] = $cell['mutationRate'];
    $agg['totals'][] = $cell['totalProcessWallMs'];
    $agg['counters'] = $cell['counters'];
    $agg['correctEveryRequest'] = ($agg['correctEveryRequest'] ?? true) && $cell['correctEveryRequest'];
    $agg['staleObserved'] = ($agg['staleObserved'] ?? false) || $cell['staleObserved'];
    $agg['perCycle'][] = [
        'totalMs' => $cell['totalProcessWallMs'],
        'correct' => $cell['correctEveryRequest'],
        'phaseTotals' => $cell['phaseTotals'],
    ];
}
foreach ($aggregated as &$agg) {
    $agg['medianTotalMs'] = round($medianOf($agg['totals']), 3);
    unset($agg['totals']);
    $phaseKeys = ['sqlMs', 'treatmentMs', 'executionMs', 'cacheIoMs'];
    $medians = [];
    foreach ($phaseKeys as $pk) {
        $medians[$pk] = round($medianOf(array_map(static fn(array $c): float => (float) ($c['phaseTotals'][$pk] ?? 0.0), $agg['perCycle'])), 3);
    }
    $agg['phaseTotals'] = $medians;
    $agg['medianPhaseSumMs'] = round($medianOf(array_map(
        static fn(array $c): float => array_sum(is_array($c['phaseTotals']) ? $c['phaseTotals'] : []),
        $agg['perCycle']
    )), 3);
}
unset($agg);

$artifact = [
    'suite' => 'result-cache-cost',
    'php' => PHP_VERSION,
    'postgres' => (string) $admin->query('SHOW server_version')->fetchColumn(),
    'products' => $productCount,
    'pageSize' => $pageSize,
    'requestsPerRun' => $requestCount,
    'cycles' => $cycles,
    'model' => 'fresh child process per request; shared filesystem cache backend; committed PostgreSQL mutations',
    'cells' => array_values($aggregated),
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'wrote ' . $out . "\n";
foreach ($aggregated as $k => $agg) {
    echo "$k: {$agg['medianTotalMs']} ms correct=" . var_export($agg['correctEveryRequest'], true) . ' stale=' . var_export($agg['staleObserved'], true)
        . ' fragExec=' . $agg['counters']['fragmentExecutions'] . ' hits=' . $agg['counters']['cacheHits'] . ' sql=' . $agg['counters']['sqlQueries'] . "\n";
}
