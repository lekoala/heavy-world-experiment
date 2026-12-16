<?php

declare(strict_types=1);

/**
 * Query and statement lifecycle (C4.1): how much database work can be reused
 * without caching business data? Compares fresh prepare-per-operation,
 * explicit prepared-statement reuse, grouped SQL and the existing kaly-db
 * abstraction behavior on a repetitive-write workload (catalogue import —
 * the fixture-construction case), direct and under controlled latency.
 *
 * Measurements per cell: logical rows, prepare calls (client-instrumented),
 * execute calls, server-side prepared statements (protocol evidence), wall
 * time, CPU, memory. Correctness: every cell re-counts inserted rows and
 * verifies value fidelity under changing parameter types. Separate probes
 * cover reuse after transaction failure and connection replacement.
 *
 * Usage: php bin/query-lifecycle.php [--rows=100,1000] [--cycles=3] [--latency=0,2] [--out=path]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$options = getopt('', ['rows::', 'cycles::', 'latency::', 'out::']);
$rowList = array_map('intval', explode(',', $options['rows'] ?? '100,1000'));
$cycles = (int) ($options['cycles'] ?? 3);
$latencyList = array_map('intval', explode(',', $options['latency'] ?? '0,2'));
$out = $options['out'] ?? $root . '/benchmarks/results/query-lifecycle.json';

$user = 'heavy';
$password = 'heavy';
$dsnDb = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
// Extract host/port/dbname for proxy wiring.
preg_match('/host=([^;]+)/', $dsnDb, $mHost);
preg_match('/port=(\d+)/', $dsnDb, $mPort);
preg_match('/dbname=([^;]+)/', $dsnDb, $mDb);
$pgHost = $mHost[1] ?? '127.0.0.1';
$pgPort = (int) ($mPort[1] ?? 55432);
$pgDb = $mDb[1] ?? 'heavy_world_test';

/**
 * Counting PDO subclass: prepares and executes are instrumented at the client
 * boundary — the structural measure of statement lifecycle work.
 */
final class CountingPdo extends PDO
{
    public int $prepares = 0;
    public int $executes = 0;

    public function prepare(string $query, array $options = []): CountingStatement|false
    {
        $this->prepares++;
        $stmt = parent::prepare($query, $options);
        if ($stmt instanceof CountingStatement) {
            $stmt->countingPdo = $this;
        }
        return $stmt;
    }

    /** @param array<string,mixed>|null $params */
    public function countExecute(): void
    {
        $this->executes++;
    }
}

final class CountingStatement extends PDOStatement
{
    /** @var CountingPdo */
    public $countingPdo;

    protected function __construct()
    {
    }

    /** @param array<string,mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        if (isset($this->countingPdo)) {
            $this->countingPdo->executes++;
        }
        return parent::execute($params);
    }
}

$connect = static function (int $port, bool $emulate = false) use ($user, $password, $pgHost, $pgDb): CountingPdo {
    $pdo = new CountingPdo(
        "pgsql:host=$pgHost;port=$port;dbname=$pgDb",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => $emulate,
            PDO::ATTR_STATEMENT_CLASS => [CountingStatement::class],
        ]
    );
    return $pdo;
};

$makeRows = static function (int $count, int $seed): array {
    // Changing values AND types across rows: int price, string sku, nullable
    // text name, bool active — reuse must survive real parameter variety.
    $rows = [];
    for ($i = 1; $i <= $count; $i++) {
        $rows[] = [
            'sku' => "SKU-$seed-$i",
            'name' => $i % 7 === 0 ? null : "Product $i «importé»",
            'price_minor' => $i * 37 + $seed,
            'active' => $i % 5 !== 0,
        ];
    }
    return $rows;
};

$setupSchema = static function (CountingPdo $pdo, string $schema): void {
    $pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
    $pdo->exec("CREATE SCHEMA $schema");
    $pdo->exec("CREATE TABLE $schema.categories (id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE $schema.products (
        id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
        category_id BIGINT NOT NULL REFERENCES $schema.categories(id),
        sku TEXT NOT NULL UNIQUE,
        name TEXT,
        price_minor INTEGER NOT NULL CHECK (price_minor >= 0),
        active BOOLEAN NOT NULL DEFAULT TRUE
    )");
    $pdo->exec("INSERT INTO $schema.categories (code, name) VALUES ('import', 'Import')");
};

$variants = ['q1fresh', 'q2reused', 'q3grouped', 'q4kalydb', 'q5emulatedReused'];

/**
 * Bind one import row with explicit types. execute(array) cannot express
 * types: a PHP false becomes '' which PostgreSQL rejects as a boolean —
 * typed binding is the correct usage, and it is part of the measured work.
 */
$bindRow = static function (PDOStatement $stmt, array $row, int $offset = 0): void {
    $stmt->bindValue($offset + 1, $row['sku'], PDO::PARAM_STR);
    $stmt->bindValue($offset + 2, $row['name'], $row['name'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue($offset + 3, $row['price_minor'], PDO::PARAM_INT);
    $stmt->bindValue($offset + 4, $row['active'], PDO::PARAM_BOOL);
};

/**
 * @param array<int,array<string,mixed>> $rows
 * @return array{prepares:int,executes:int,wallMs:float,serverPrepared:int}
 */
$runVariant = static function (string $variant, CountingPdo $pdo, string $schema, array $rows) use ($bindRow): array {
    $start = hrtime(true);
    $table = "$schema.products";
    switch ($variant) {
        case 'q1fresh':
            foreach ($rows as $row) {
                $stmt = $pdo->prepare("INSERT INTO $table (category_id, sku, name, price_minor, active) VALUES (1, ?, ?, ?, ?)");
                $bindRow($stmt, $row);
                $stmt->execute();
            }
            break;
        case 'q2reused':
        case 'q5emulatedReused':
            $stmt = $pdo->prepare("INSERT INTO $table (category_id, sku, name, price_minor, active) VALUES (1, ?, ?, ?, ?)");
            foreach ($rows as $row) {
                $bindRow($stmt, $row);
                $stmt->execute();
            }
            break;
        case 'q3grouped':
            // Different failure contract: one statement per chunk — a chunk
            // fails or succeeds atomically. Classified separately, not blended.
            foreach (array_chunk($rows, 100) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '(1, ?, ?, ?, ?)'));
                $params = [];
                foreach ($chunk as $row) {
                    $params[] = $row['sku'];
                    $params[] = $row['name'];
                    $params[] = $row['price_minor'];
                    $params[] = $row['active'];
                }
                $stmt = $pdo->prepare("INSERT INTO $table (category_id, sku, name, price_minor, active) VALUES $placeholders");
                $pos = 0;
                foreach ($chunk as $row) {
                    $bindRow($stmt, $row, $pos);
                    $pos += 4;
                }
                $stmt->execute();
            }
            break;
        case 'q4kalydb':
            $db = new Kaly\Db\Database($pdo);
            $products = $db->table($table);
            foreach ($rows as $row) {
                $products->insert([
                    'category_id' => 1,
                    'sku' => $row['sku'],
                    'name' => $row['name'],
                    'price_minor' => $row['price_minor'],
                    'active' => $row['active'],
                ]);
            }
            break;
        default:
            throw new LogicException($variant);
    }
    $wallMs = (hrtime(true) - $start) / 1e6;
    $serverPrepared = (int) $pdo->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn();
    return [
        'prepares' => $pdo->prepares,
        'executes' => $pdo->executes,
        'wallMs' => round($wallMs, 3),
        'serverPrepared' => $serverPrepared,
    ];
};

$cells = [];
foreach ($latencyList as $latencyMs) {
    $port = $pgPort;
    $proxyProc = null;
    $statsFile = null;
    if ($latencyMs > 0) {
        $port = 20000 + $latencyMs * 100 + random_int(0, 50);
        $statsFile = sys_get_temp_dir() . "/ql-proxy-$port.stats";
        $proxyBin = $root . '/benchmarks/infra/latency-proxy.php';
        $proxyProc = proc_open(
            implode(' ', array_map('escapeshellarg', [PHP_BINARY, $proxyBin, (string) $port, (string) $pgPort, (string) $latencyMs, $statsFile])),
            [],
            $pipes
        );
        usleep(300000);
    }

    foreach ($rowList as $rowCount) {
        $cell = ['latencyMs' => $latencyMs, 'rows' => $rowCount, 'variants' => []];
        foreach ($variants as $variant) {
            $runs = [];
            for ($cycle = 0; $cycle < $cycles; $cycle++) {
                $emulate = $variant === 'q5emulatedReused';
                $pdo = $connect($port, $emulate);
                $schema = 'ql_' . bin2hex(random_bytes(3));
                $setupSchema($pdo, $schema);
                $rows = $makeRows($rowCount, $cycle);
                $result = $runVariant($variant, $pdo, $schema, $rows);
                // Correctness: every logical row landed with value fidelity
                // under changing types (null names, bools, ints).
                $inserted = (int) $pdo->query("SELECT count(*) FROM $schema.products")->fetchColumn();
                $nullNames = (int) $pdo->query("SELECT count(*) FROM $schema.products WHERE name IS NULL")->fetchColumn();
                $inactive = (int) $pdo->query("SELECT count(*) FROM $schema.products WHERE active = false")->fetchColumn();
                $expectedNulls = intdiv($rowCount, 7);
                $expectedInactive = intdiv($rowCount, 5);
                $result['insertedRows'] = $inserted;
                $result['correct'] = $inserted === $rowCount && $nullNames === $expectedNulls && $inactive === $expectedInactive;
                $usage = getrusage();
                $result['cpuUserMs'] = $usage['ru_utime.tv_sec'] * 1000 + intdiv($usage['ru_utime.tv_usec'], 1000);
                $result['memoryPeakBytes'] = memory_get_peak_usage(true);
                $runs[] = $result;
                $pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
                unset($pdo);
            }
            $walls = array_map(static fn(array $r): float => $r['wallMs'], $runs);
            sort($walls);
            $cell['variants'][$variant] = [
                'wallMs' => round($walls[intdiv(count($walls), 2)], 3),
                'wallMin' => round(min($walls), 3),
                'wallMax' => round(max($walls), 3),
                'prepares' => $runs[0]['prepares'],
                'executes' => $runs[0]['executes'],
                'serverPrepared' => $runs[0]['serverPrepared'],
                'insertedRows' => $runs[0]['insertedRows'],
                'correct' => $runs[0]['correct'] && $runs[count($runs) - 1]['correct'],
            ];
        }
        $cells[] = $cell;
        echo "cell l$latencyMs-rows$rowCount done\n";
    }

    if ($proxyProc !== null) {
        proc_terminate($proxyProc);
        proc_close($proxyProc);
    }
}

// ---- Correctness probes (single runs, structural evidence) ----
$probes = [];

// Probe 1: statement reuse after transaction failure and recovery.
{
    $pdo = $connect($pgPort);
    $schema = 'qlprobe_' . bin2hex(random_bytes(3));
    $setupSchema($pdo, $schema);
    $stmt = $pdo->prepare("INSERT INTO $schema.products (category_id, sku, name, price_minor, active) VALUES (1, ?, ?, ?, ?)");
    $stmt->bindValue(1, 'PRE-TX'); $stmt->bindValue(2, 'a'); $stmt->bindValue(3, 1, PDO::PARAM_INT); $stmt->bindValue(4, true, PDO::PARAM_BOOL); $stmt->execute();
    $pdo->beginTransaction();
    $stmt->bindValue(1, 'IN-TX'); $stmt->bindValue(2, 'b'); $stmt->bindValue(3, 2, PDO::PARAM_INT); $stmt->bindValue(4, true, PDO::PARAM_BOOL); $stmt->execute();
    try {
        $stmt->bindValue(1, 'IN-TX'); $stmt->bindValue(2, 'b'); $stmt->bindValue(3, 2, PDO::PARAM_INT); $stmt->bindValue(4, true, PDO::PARAM_BOOL); $stmt->execute(); // duplicate sku inside tx -> error, tx aborted
    } catch (PDOException) {
    }
    $rolledBack = $pdo->rollBack();
    // Reuse the SAME statement object after rollback.
    $reuseOk = true;
    try {
        $stmt->bindValue(1, 'POST-ROLLBACK'); $stmt->bindValue(2, 'c'); $stmt->bindValue(3, 3, PDO::PARAM_INT); $stmt->bindValue(4, true, PDO::PARAM_BOOL); $stmt->execute();
    } catch (Throwable) {
        $reuseOk = false;
    }
    $count = (int) $pdo->query("SELECT count(*) FROM $schema.products")->fetchColumn();
    $probes['reuseAfterRollback'] = [
        'reuseSucceeds' => $reuseOk,
        'finalRows' => $count,
        'expectedRows' => 2, // PRE-TX committed + POST-ROLLBACK; IN-TX rolled back
        'correct' => $reuseOk && $count === 2,
    ];
    $pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
}

// Probe 2: a prepared statement is connection-local — it does not survive
// connection replacement. Documented contract, verified.
{
    $pdo = $connect($pgPort);
    $schema = 'qlprobe_' . bin2hex(random_bytes(3));
    $setupSchema($pdo, $schema);
    $stmt = $pdo->prepare("INSERT INTO $schema.products (category_id, sku, name, price_minor, active) VALUES (1, ?, ?, ?, ?)");
    $stmt->bindValue(1, 'CONN1'); $stmt->bindValue(2, 'x'); $stmt->bindValue(3, 1, PDO::PARAM_INT); $stmt->bindValue(4, true, PDO::PARAM_BOOL); $stmt->execute();
    $serverBefore = (int) $pdo->query('SELECT count(*) FROM pg_prepared_statements')->fetchColumn();
    unset($pdo); // connection dropped — server-side statement dies with it
    $pdo2 = $connect($pgPort);
    // The client-side object cannot be meaningfully re-executed: its connection
    // is gone. Measure what actually happens.
    $reuseAfterClose = 'untested';
    try {
        $stmt->bindValue(1, 'CONN2'); $stmt->bindValue(2, 'y'); $stmt->bindValue(3, 2, PDO::PARAM_INT); $stmt->bindValue(4, true, PDO::PARAM_BOOL); $stmt->execute();
        $reuseAfterClose = 'executed-without-error';
    } catch (Throwable $e) {
        $reuseAfterClose = 'error: ' . substr($e->getMessage(), 0, 80);
    }
    $probes['connectionReplacement'] = [
        'serverPreparedBeforeClose' => $serverBefore,
        'reuseAfterConnectionClose' => $reuseAfterClose,
        'note' => 'a PDOStatement pins its connection internally: unset of the PDO handle does not close the connection while a statement object lives',
    ];
    $pdo2->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
}

// Probe 3: type fidelity across emulated vs native prepares — boolean,
// null and int round-trips through a reused statement.
{
    $typeResults = [];
    foreach ([false, true] as $emulate) {
        $pdo = $connect($pgPort, $emulate);
        $schema = 'qlprobe_' . bin2hex(random_bytes(3));
        $setupSchema($pdo, $schema);
        $stmt = $pdo->prepare("INSERT INTO $schema.products (category_id, sku, name, price_minor, active) VALUES (1, ?, ?, ?, ?)");
        $stmt->bindValue(1, 'T1'); $stmt->bindValue(2, null, PDO::PARAM_NULL); $stmt->bindValue(3, 0, PDO::PARAM_INT); $stmt->bindValue(4, false, PDO::PARAM_BOOL); $stmt->execute();
        $stmt->bindValue(1, 'T2'); $stmt->bindValue(2, 'text'); $stmt->bindValue(3, 999999, PDO::PARAM_INT); $stmt->bindValue(4, true, PDO::PARAM_BOOL); $stmt->execute();
        $row = $pdo->query("SELECT price_minor, active, name FROM $schema.products WHERE sku = 'T1'")->fetch(PDO::FETCH_ASSOC);
        $typeResults[$emulate ? 'emulated' : 'native'] = [
            'falseIsStoredFalse' => $row['active'] === false,
            'zeroIsStored' => (int) $row['price_minor'] === 0,
            'nullNameStored' => $row['name'] === null,
        ];
        $pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
    }
    $probes['typeFidelity'] = $typeResults;
}

$versions = [];
$composer = json_decode((string) file_get_contents($root . '/composer.lock'), true);
foreach ($composer['packages'] ?? [] as $pkg) {
    if ($pkg['name'] === 'lekoala/kaly-db') {
        $versions['lekoala/kaly-db'] = $pkg['version'];
    }
}

$artifact = [
    'suite' => 'query-lifecycle',
    'php' => PHP_VERSION,
    'postgres' => (static function () use ($connect, $pgPort): string {
        $pdo = $connect($pgPort);
        return (string) $pdo->query('SHOW server_version')->fetchColumn();
    })(),
    'versions' => $versions,
    'cycles' => $cycles,
    'cells' => $cells,
    'probes' => $probes,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'wrote ' . $out . "\n";
