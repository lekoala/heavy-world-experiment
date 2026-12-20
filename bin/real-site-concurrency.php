<?php

declare(strict_types=1);

/**
 * Real-site concurrency transfer probe: identical PostgreSQL-backed HTTP work
 * across blocking and Fiber-native nonblocking runtime/database mechanisms.
 *
 * Usage: php bin/real-site-concurrency.php [--duration=2] [--concurrencies=1,8,32] [--workloads=static,read,write,wait] [--repetitions=3] [--out=path]
 */

$root = dirname(__DIR__);
$experiment = $root . '/experiments/real-site-concurrency';
$options = getopt('', [
    'duration::', 'concurrencies::', 'workloads::', 'runtimes::', 'repetitions::',
    'pool::', 'wait-ms::', 'product-count::', 'base-port::', 'out::', 'image::', 'postgres-container::',
    'fpm-workers::', 'bootgly-workers::', 'server-cpus::', 'suite::', 'phase::',
]);

$durationSeconds = max(0.5, (float) ($options['duration'] ?? 2.0));
$concurrencies = array_values(array_filter(array_map(
    static fn(string $value): int => max(1, (int) trim($value)),
    explode(',', (string) ($options['concurrencies'] ?? '1,8,32')),
)));
$workloads = array_values(array_filter(array_map(
    static fn(string $value): string => trim($value),
    explode(',', (string) ($options['workloads'] ?? 'static,read,write,wait')),
)));
$runtimeNames = array_values(array_filter(array_map(
    static fn(string $value): string => trim($value),
    explode(',', (string) ($options['runtimes'] ?? 'fpm-pdo,bootgly-pdo,amphp-pdo,amphp-kinetis,hibla')),
)));
$repetitions = max(1, (int) ($options['repetitions'] ?? 3));
$pool = max(1, (int) ($options['pool'] ?? 32));
$basePort = max(1024, (int) ($options['base-port'] ?? 18120));
$waitMs = max(0, (int) ($options['wait-ms'] ?? 50));
$productCount = max(1, (int) ($options['product-count'] ?? 10000));
$out = (string) ($options['out'] ?? $root . '/benchmarks/results/real-site-concurrency.json');
$image = (string) ($options['image'] ?? 'heavy-world-php86-real-site:1');
$fpmWorkers = max(1, (int) ($options['fpm-workers'] ?? 1));
$bootglyWorkers = max(1, (int) ($options['bootgly-workers'] ?? 1));
$serverCpus = trim((string) ($options['server-cpus'] ?? ''));
$suite = (string) ($options['suite'] ?? 'real-site-concurrency');
$phase = (string) ($options['phase'] ?? 'phase-d1-blocking-application-work-transfer');

$allowedWorkloads = ['static', 'read', 'write', 'wait', 'catalog', 'report', 'checkout', 'mixed'];
$baseRuntimeName = static function (string $runtime): string {
    return (string) preg_replace('/@\d+$/', '', $runtime);
};
$explicitWorkerCount = static function (string $runtime): ?int {
    if (preg_match('/@(\d+)$/', $runtime, $matches) !== 1) {
        return null;
    }
    $workers = (int) $matches[1];
    if ($workers < 1) {
        throw new RuntimeException('runtime worker count override must be positive');
    }
    return $workers;
};
$allowedRuntimes = ['fpm-pdo', 'bootgly-pdo', 'amphp-pdo', 'amphp-kinetis', 'hibla', 'kaly-fpm-pdo', 'kaly-hibla-pdo', 'kaly-hibla-pg'];
$invalidRuntimes = array_filter($runtimeNames, static function (string $runtime) use ($allowedRuntimes, $baseRuntimeName, $explicitWorkerCount): bool {
    $base = $baseRuntimeName($runtime);
    if (!in_array($base, $allowedRuntimes, true)) {
        return true;
    }
    return $explicitWorkerCount($runtime) !== null && !in_array($base, ['fpm-pdo', 'bootgly-pdo', 'kaly-fpm-pdo'], true);
});
if (array_diff($workloads, $allowedWorkloads) !== [] || $invalidRuntimes !== []) {
    throw new RuntimeException('unknown workload or runtime in matrix');
}
if ((in_array('mixed', $workloads, true) || in_array('checkout', $workloads, true)) && $productCount < 2) {
    throw new RuntimeException('checkout and mixed workloads require at least two products');
}
if ($serverCpus !== '' && (!is_numeric($serverCpus) || (float) $serverCpus <= 0)) {
    throw new RuntimeException('--server-cpus must be a positive CPU quota');
}
if (!is_dir($experiment . '/vendor')) {
    throw new RuntimeException('missing experiment vendor directory; run composer install in experiments/real-site-concurrency');
}

$fixtureDsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$parsePgsqlDsn = static function (string $dsn): array {
    $conninfo = (string) preg_replace('/^pgsql:/i', '', $dsn);
    $parts = [];
    $length = strlen($conninfo);
    $offset = 0;
    while ($offset < $length) {
        while ($offset < $length && (ctype_space($conninfo[$offset]) || $conninfo[$offset] === ';')) {
            $offset++;
        }
        if ($offset >= $length) {
            break;
        }
        $keyStart = $offset;
        while ($offset < $length && !ctype_space($conninfo[$offset]) && !in_array($conninfo[$offset], ['=', ';'], true)) {
            $offset++;
        }
        $key = substr($conninfo, $keyStart, $offset - $keyStart);
        while ($offset < $length && ctype_space($conninfo[$offset])) {
            $offset++;
        }
        if ($key === '' || $offset >= $length || $conninfo[$offset] !== '=') {
            throw new RuntimeException('malformed PostgreSQL DSN near offset ' . $keyStart);
        }
        $offset++;
        while ($offset < $length && ctype_space($conninfo[$offset])) {
            $offset++;
        }
        $value = '';
        if ($offset < $length && $conninfo[$offset] === "'") {
            $offset++;
            while ($offset < $length && $conninfo[$offset] !== "'") {
                if ($conninfo[$offset] === '\\' && $offset + 1 < $length) {
                    $offset++;
                }
                $value .= $conninfo[$offset];
                $offset++;
            }
            if ($offset >= $length) {
                throw new RuntimeException('unterminated quoted PostgreSQL DSN value for ' . $key);
            }
            $offset++;
        } else {
            while ($offset < $length && !ctype_space($conninfo[$offset]) && $conninfo[$offset] !== ';') {
                if ($conninfo[$offset] === '\\' && $offset + 1 < $length) {
                    $offset++;
                }
                $value .= $conninfo[$offset];
                $offset++;
            }
        }
        $parts[$key] = $value;
    }
    return $parts;
};
$fixtureDsnParts = $parsePgsqlDsn($fixtureDsn);
$supportedDsnKeys = ['host', 'hostaddr', 'port', 'dbname', 'user', 'password'];
$unsupportedDsnKeys = array_diff(array_keys($fixtureDsnParts), $supportedDsnKeys);
if ($unsupportedDsnKeys !== []) {
    throw new RuntimeException('unsupported HEAVY_WORLD_DSN options for real-site runtime containers: ' . implode(',', $unsupportedDsnKeys));
}
$fixtureUser = getenv('HEAVY_WORLD_USER') ?: ($fixtureDsnParts['user'] ?? 'heavy');
$fixturePassword = getenv('HEAVY_WORLD_PASSWORD') ?: ($fixtureDsnParts['password'] ?? 'heavy');
$runtimeDbHost = (string) (($fixtureDsnParts['hostaddr'] ?? '') !== '' ? $fixtureDsnParts['hostaddr'] : ($fixtureDsnParts['host'] ?? ''));
$runtimeDbPort = (int) ($fixtureDsnParts['port'] ?? 5432);
$runtimeDbName = $fixtureDsnParts['dbname'] ?? $fixtureUser;
if ($runtimeDbHost === '' || str_starts_with($runtimeDbHost, '/') || str_contains($runtimeDbHost, ',')) {
    throw new RuntimeException('real-site runtime containers require one TCP host or hostaddr in HEAVY_WORLD_DSN');
}
$connectFixture = static function () use ($fixtureDsn, $fixtureUser, $fixturePassword): PDO {
    return PDO::connect($fixtureDsn, $fixtureUser, $fixturePassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
};
$fixturePdo = $connectFixture();
$fixtureBackendPid = (int) $fixturePdo->query('SELECT pg_backend_pid()')->fetchColumn();
$postgresVersion = (string) $fixturePdo->query('SHOW server_version')->fetchColumn();
$productRows = (int) $fixturePdo->query('SELECT count(*) FROM real_site.rs_products')->fetchColumn();
if ($productRows !== $productCount) {
    throw new RuntimeException('real_site fixture mismatch: expected ' . $productCount . ' products, found ' . $productRows . '; run php bin/real-site-setup.php');
}

$resetFixture = static function () use ($fixturePdo): void {
    $fixturePdo->exec('TRUNCATE real_site.rs_order_lines, real_site.rs_orders, real_site.rs_products RESTART IDENTITY CASCADE');
    $fixturePdo->exec("INSERT INTO real_site.rs_products (sku, name, price_minor, active, category, stock)
        SELECT 'real-site-product-' || g, 'Real site product ' || g, 500 + g * 17, TRUE, g % 20, 100000 + g
        FROM generate_series(1, 10000) g");
    $fixturePdo->exec('ANALYZE real_site.rs_products');
    $fixturePdo->exec('CHECKPOINT');
};
$checkoutProductIds = static function (int $sequence) use ($productCount): array {
    $first = 1 + (($sequence * 37) % $productCount);
    $second = (($first - 1 + 4999) % $productCount) + 1;
    if ($second === $first && $productCount > 1) {
        $second = ($first % $productCount) + 1;
    }
    return [$first, $second];
};
$fixtureCounts = static function () use ($fixturePdo, $checkoutProductIds): array {
    $orders = $fixturePdo->query('SELECT id, reference, username, organization, status, total_minor, created_at FROM real_site.rs_orders')->fetchAll();
    $lines = $fixturePdo->query('SELECT order_id, sku, quantity, unit_price_minor FROM real_site.rs_order_lines')->fetchAll();
    $invalidOrders = 0;
    $orderIds = [];
    $checkoutOrders = 0;
    $expectedStockUnitsDecremented = 0;
    $expectedCreatedAt = strtotime('2026-01-01 00:00:00+00');
    $orderExpectations = [];
    foreach ($orders as $order) {
        $orderId = (int) $order['id'];
        $orderIds[$orderId] = true;
        $validReference = preg_match('/^(checkout|rs)-.*-(\d+)$/', (string) $order['reference'], $matches) === 1;
        $kind = $validReference ? $matches[1] : '';
        $sequence = $validReference ? (int) $matches[2] : -1;
        $expectedUser = ($sequence % 2) === 0 ? 'user-a' : 'user-b';
        $expectedOrganization = ($sequence % 2) === 0 ? 'org-a' : 'org-b';
        $expectedLines = [];
        $expectedTotal = 0;
        if ($validReference && $kind === 'rs') {
            $expectedTotal = 1234;
            $expectedLines = [['productId' => 1, 'quantity' => 2, 'unitPriceMinor' => 617]];
        } elseif ($validReference && $kind === 'checkout') {
            [$firstProduct, $secondProduct] = $checkoutProductIds($sequence);
            $expectedLines = [
                ['productId' => $firstProduct, 'quantity' => 1, 'unitPriceMinor' => 500 + $firstProduct * 17],
                ['productId' => $secondProduct, 'quantity' => 2, 'unitPriceMinor' => 500 + $secondProduct * 17],
            ];
            usort($expectedLines, static fn(array $left, array $right): int => $left['productId'] <=> $right['productId']);
            $expectedTotal = array_sum(array_map(static fn(array $item): int => $item['quantity'] * $item['unitPriceMinor'], $expectedLines));
        }
        $validOrder = $validReference
            && $order['username'] === $expectedUser
            && $order['organization'] === $expectedOrganization
            && $order['status'] === 'pending'
            && (int) $order['total_minor'] === $expectedTotal
            && strtotime((string) $order['created_at']) === $expectedCreatedAt;
        if (!$validOrder) {
            $invalidOrders++;
        } else {
            $orderExpectations[$orderId] = $expectedLines;
            if ($kind === 'checkout') {
                $checkoutOrders++;
                $expectedStockUnitsDecremented += array_sum(array_column($expectedLines, 'quantity'));
            }
        }
    }
    $invalidOrderLines = 0;
    $linesByOrder = [];
    foreach ($lines as $line) {
        $orderId = (int) $line['order_id'];
        $linesByOrder[$orderId][] = $line;
    }
    $ordersWithoutExactlyExpectedLines = 0;
    foreach ($orderExpectations as $orderId => $expectedLines) {
        $actualLines = $linesByOrder[$orderId] ?? [];
        if (count($actualLines) !== count($expectedLines)) {
            $ordersWithoutExactlyExpectedLines++;
            $invalidOrderLines += abs(count($actualLines) - count($expectedLines));
        }
        $actualByProduct = [];
        foreach ($actualLines as $line) {
            if (preg_match('/^real-site-product-(\d+)$/', (string) $line['sku'], $matches) !== 1) {
                $invalidOrderLines++;
                continue;
            }
            $actualByProduct[(int) $matches[1]] = [
                'quantity' => (int) $line['quantity'],
                'unitPriceMinor' => (int) $line['unit_price_minor'],
            ];
        }
        foreach ($expectedLines as $expectedLine) {
            $actual = $actualByProduct[$expectedLine['productId']] ?? null;
            if ($actual === null
                || $actual['quantity'] !== $expectedLine['quantity']
                || $actual['unitPriceMinor'] !== $expectedLine['unitPriceMinor']) {
                $invalidOrderLines++;
            }
        }
    }
    foreach ($linesByOrder as $orderId => $orphanLines) {
        if (!isset($orderExpectations[$orderId])) {
            $invalidOrderLines += count($orphanLines);
        }
    }
    $stockRow = $fixturePdo->query('SELECT COALESCE(sum((100000 + id) - stock), 0), count(*) FILTER (WHERE stock < 100000 + id) FROM real_site.rs_products')->fetch(PDO::FETCH_NUM);
    $stockUnitsDecremented = (int) $stockRow[0];
    $productsWithStockDecremented = (int) $stockRow[1];
    return [
        'orders' => count($orders),
        'orderLines' => count($lines),
        'checkoutOrders' => $checkoutOrders,
        'invalidOrders' => $invalidOrders,
        'invalidOrderLines' => $invalidOrderLines,
        'ordersWithoutExactlyOneLine' => $ordersWithoutExactlyExpectedLines,
        'stockUnitsDecremented' => $stockUnitsDecremented,
        'productsWithStockDecremented' => $productsWithStockDecremented,
        'expectedStockUnitsDecremented' => $expectedStockUnitsDecremented,
    ];
};

$databaseConnections = static function (float $sinceUnix) use ($fixturePdo, $fixtureBackendPid): array {
    $rows = $fixturePdo->query("SELECT pid AS backend_pid, state, extract(epoch from backend_start) AS backend_start_unix FROM pg_stat_activity WHERE datname = current_database() AND backend_type = 'client backend'")->fetchAll();
    $states = [];
    $total = 0;
    $runtime = 0;
    foreach ($rows as $row) {
        $state = (string) ($row['state'] ?? 'unknown');
        $states[$state] = ($states[$state] ?? 0) + 1;
        $total++;
        if ((int) $row['backend_pid'] !== $fixtureBackendPid && (float) $row['backend_start_unix'] >= $sinceUnix - 1.0) {
            $runtime++;
        }
    }
    ksort($states);
    return [
        'totalClientBackends' => $total,
        'fixtureBackendPid' => $fixtureBackendPid,
        'runtimeClientBackends' => $runtime,
        'sinceServerStartUnix' => round($sinceUnix, 3),
        'states' => $states,
    ];
};

$runCommand = static function (array $command, ?string $cwd = null): array {
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        throw new RuntimeException('cannot start ' . implode(' ', $command));
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return ['exit' => $exit, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
};

$postgresContainer = trim((string) ($options['postgres-container'] ?? ''));
if ($postgresContainer === '') {
    $defaultEndpoint = in_array(strtolower($runtimeDbHost), ['127.0.0.1', 'localhost', '::1'], true) && $runtimeDbPort === 55432;
    if (!$defaultEndpoint) {
        throw new RuntimeException('HEAVY_WORLD_DSN does not use the default local PostgreSQL endpoint; pass --postgres-container=<id-or-name> for the container backing that endpoint so resource attribution cannot target the wrong service');
    }
    $postgresContainer = trim($runCommand(['docker', 'compose', 'ps', '-q', 'postgres'], $root)['stdout']);
    if ($postgresContainer === '') {
        $candidates = [];
        exec('docker ps --format ' . escapeshellarg('{{.ID}} {{.Ports}}') . ' 2>/dev/null', $candidates);
        foreach ($candidates as $candidate) {
            if (str_contains($candidate, '55432')) {
                $postgresContainer = trim((string) preg_split('/\s+/', $candidate)[0]);
                break;
            }
        }
    }
}
if ($postgresContainer === '') {
    throw new RuntimeException('PostgreSQL service is not running on host port 55432; run docker compose up -d --wait postgres');
}
$postgresContainer = trim($runCommand(['docker', 'inspect', '-f', '{{.Id}}', $postgresContainer])['stdout']);
$postgresRootPid = (int) trim($runCommand(['docker', 'inspect', '-f', '{{.State.Pid}}', $postgresContainer])['stdout']);
if ($postgresRootPid <= 0) {
    throw new RuntimeException('cannot resolve PostgreSQL container root pid');
}
$clockTick = max(1, (int) trim($runCommand(['getconf', 'CLK_TCK'])['stdout'] ?: '100'));
$hostCpuCount = max(1, (int) trim((string) shell_exec('nproc 2>/dev/null')));

$processRows = static function (): array {
    $rows = [];
    exec('ps -eo pid=,ppid=,args= 2>/dev/null', $rows);
    $result = [];
    foreach ($rows as $row) {
        if (preg_match('/^\s*(\d+)\s+(\d+)\s+(.*)$/', trim($row), $matches)) {
            $result[(int) $matches[1]] = ['ppid' => (int) $matches[2], 'command' => $matches[3]];
        }
    }
    return $result;
};

$treePids = static function (array $rootPids) use ($processRows): array {
    $rows = $processRows();
    $children = [];
    foreach ($rows as $pid => $row) {
        $children[$row['ppid']][] = $pid;
    }
    $result = [];
    $stack = array_map('intval', $rootPids);
    while ($stack !== []) {
        $pid = array_pop($stack);
        if (isset($result[$pid])) {
            continue;
        }
        $result[$pid] = true;
        foreach ($children[$pid] ?? [] as $child) {
            $stack[] = $child;
        }
    }
    return array_keys($result);
};

$treeDetails = static function (array $rootPids) use ($treePids, $processRows): array {
    $rows = $processRows();
    $details = [];
    foreach ($treePids($rootPids) as $pid) {
        $details[] = ['pid' => $pid, 'command' => $rows[$pid]['command'] ?? ''];
    }
    return $details;
};

$procStats = static function (array $rootPids) use ($treePids): array {
    $rss = 0;
    $jiffies = 0;
    $processes = 0;
    foreach ($treePids($rootPids) as $pid) {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if (is_string($stat) && preg_match('/\)\s+(.*)$/', $stat, $matches)) {
            $fields = preg_split('/\s+/', trim($matches[1]));
            $jiffies += (int) ($fields[11] ?? 0) + (int) ($fields[12] ?? 0);
            $processes++;
        }
        $status = @file_get_contents('/proc/' . $pid . '/status');
        if (is_string($status) && preg_match('/VmRSS:\s+(\d+)\s+kB/', $status, $matches)) {
            $rss += (int) $matches[1] * 1024;
        }
    }
    return ['rssBytes' => $rss, 'cpuJiffies' => $jiffies, 'processes' => $processes];
};

$cpuMsDelta = static function (array $after, array $before) use ($clockTick): float {
    return round(max(0, (int) $after['cpuJiffies'] - (int) $before['cpuJiffies']) * 1000 / $clockTick, 3);
};

$containerStats = static function (string $container) use ($runCommand): array {
    static $cgroupPaths = [];

    if (!array_key_exists($container, $cgroupPaths)) {
        $path = null;
        $pid = trim($runCommand(['docker', 'inspect', '-f', '{{.State.Pid}}', $container])['stdout']);
        $cgroupText = is_numeric($pid) ? @file_get_contents('/proc/' . $pid . '/cgroup') : false;
        if (is_string($cgroupText)) {
            foreach (explode("\n", trim($cgroupText)) as $line) {
                if (str_starts_with($line, '0::')) {
                    $candidate = '/sys/fs/cgroup' . substr($line, 3);
                    if (is_dir($candidate)) {
                        $path = $candidate;
                        break;
                    }
                }
            }
        }
        if ($path === null) {
            $fallback = '/sys/fs/cgroup/system.slice/docker-' . $container . '.scope';
            $path = is_dir($fallback) ? $fallback : null;
        }
        $cgroupPaths[$container] = $path;
    }

    $path = $cgroupPaths[$container];
    $cpuText = $path === null ? false : @file_get_contents($path . '/cpu.stat');
    $cpu = ['usageUsec' => null, 'userUsec' => null, 'systemUsec' => null];
    if (is_string($cpuText)) {
        foreach (explode("\n", trim($cpuText)) as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (($parts[0] ?? '') === 'usage_usec') {
                $cpu['usageUsec'] = (int) $parts[1];
            } elseif (($parts[0] ?? '') === 'user_usec') {
                $cpu['userUsec'] = (int) $parts[1];
            } elseif (($parts[0] ?? '') === 'system_usec') {
                $cpu['systemUsec'] = (int) $parts[1];
            }
        }
    }
    return [
        'cgroupPath' => $path,
        'cpu' => $cpu,
        'memoryCurrentBytes' => $path === null ? 0 : (int) (@file_get_contents($path . '/memory.current') ?: 0),
        'memoryPeakBytes' => $path === null ? 0 : (int) (@file_get_contents($path . '/memory.peak') ?: 0),
    ];
};

$containerCpuMsDelta = static function (array $after, array $before): ?float {
    $end = $after['cpu']['usageUsec'] ?? null;
    $start = $before['cpu']['usageUsec'] ?? null;
    if (!is_int($end) || !is_int($start)) {
        return null;
    }
    return round(max(0, $end - $start) / 1000, 3);
};

$percentile = static function (array $values, float $quantile): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $index = (int) ceil($quantile * count($values)) - 1;
    return (float) $values[max(0, min(count($values) - 1, $index))];
};

$latencySummary = static function (array $latencies) use ($percentile): array {
    if ($latencies === []) {
        return ['minMs' => 0.0, 'meanMs' => 0.0, 'p50Ms' => 0.0, 'p90Ms' => 0.0, 'p95Ms' => 0.0, 'p99Ms' => 0.0, 'maxMs' => 0.0];
    }
    return [
        'minMs' => round(min($latencies), 3),
        'meanMs' => round(array_sum($latencies) / count($latencies), 3),
        'p50Ms' => round($percentile($latencies, 0.50), 3),
        'p90Ms' => round($percentile($latencies, 0.90), 3),
        'p95Ms' => round($percentile($latencies, 0.95), 3),
        'p99Ms' => round($percentile($latencies, 0.99), 3),
        'maxMs' => round(max($latencies), 3),
    ];
};

$startRuntime = static function (string $runtime, int $port, int $workers, int $pool) use ($root, $image, $runCommand, $serverCpus, $baseRuntimeName, $runtimeDbHost, $runtimeDbPort, $runtimeDbName, $fixtureUser, $fixturePassword): array {
    $startedAtUnix = microtime(true);
    $name = 'hw-real-site-' . bin2hex(random_bytes(6));
    $envValues = [
        'RS_DB_HOST' => $runtimeDbHost,
        'RS_DB_PORT' => (string) $runtimeDbPort,
        'RS_DB_NAME' => $runtimeDbName,
        'RS_DB_USER' => $fixtureUser,
        'RS_DB_PASSWORD' => $fixturePassword,
    ];
    foreach ($envValues as $envName => $envValue) {
        if (str_contains($envValue, "\n") || str_contains($envValue, "\r")) {
            throw new RuntimeException($envName . ' must not contain line breaks');
        }
    }
    $envFile = tempnam(sys_get_temp_dir(), 'hw-real-site-env-');
    if ($envFile === false) {
        throw new RuntimeException('cannot create runtime environment file');
    }
    chmod($envFile, 0600);
    $envContent = '';
    foreach ($envValues as $envName => $envValue) {
        $envContent .= $envName . '=' . $envValue . "\n";
    }
    file_put_contents($envFile, $envContent, LOCK_EX);
    $command = [
        'docker', 'run', '-d', '--name', $name, '--network', 'host',
        '--ulimit', 'nofile=65536:65536',
        '--env-file', $envFile,
        '-v', $root . ':/app', '-w', '/app/experiments/real-site-concurrency', $image,
    ];
    if ($serverCpus !== '') {
        array_splice($command, 5, 0, ['--cpus', $serverCpus]);
    }
    $runtimeCommand = match ($baseRuntimeName($runtime)) {
        'fpm-pdo' => ['php', 'servers/fpm-runtime.php', '--port=' . $port, '--workers=' . $workers],
        'kaly-fpm-pdo' => ['php', 'servers/fpm-runtime.php', '--port=' . $port, '--workers=' . $workers, '--script=kaly-app/public/index.php'],
        'kaly-hibla-pdo' => ['php', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', '-d', 'zend.assertions=-1', 'servers/hibla-kaly.php', '--port=' . $port, '--driver=pdo'],
        'kaly-hibla-pg' => ['php', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', '-d', 'zend.assertions=-1', 'servers/hibla-kaly.php', '--port=' . $port, '--driver=hibla', '--pool=' . $pool],
        'bootgly-pdo' => ['php', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', '-d', 'zend.assertions=-1', 'servers/bootgly.php', '--port=' . $port, '--workers=' . $workers],
        'amphp-pdo' => ['php', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', '-d', 'zend.assertions=-1', 'servers/amphp.php', '--port=' . $port, '--driver=pdo'],
        'amphp-kinetis' => ['php', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', '-d', 'zend.assertions=-1', 'servers/amphp.php', '--port=' . $port, '--driver=kinetis', '--pool=' . $pool],
        'hibla' => ['php', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', '-d', 'zend.assertions=-1', 'servers/hibla.php', '--port=' . $port, '--pool=' . $pool],
        default => throw new RuntimeException('unknown runtime ' . $runtime),
    };
    foreach ($runtimeCommand as $part) {
        $command[] = $part;
    }
    try {
        $result = $runCommand($command);
    } finally {
        @unlink($envFile);
    }
    $container = trim($result['stdout']);
    if ($result['exit'] !== 0 || $container === '') {
        throw new RuntimeException('runtime container did not start: ' . trim($result['stderr']));
    }
    $inspect = $runCommand(['docker', 'inspect', '-f', '{{.State.Pid}}', $container]);
    $rootPid = (int) trim($inspect['stdout']);
    if ($rootPid <= 0) {
        throw new RuntimeException('runtime container has no root pid');
    }
    return ['name' => $name, 'container' => $container, 'rootPid' => $rootPid, 'startedAtUnix' => $startedAtUnix];
};

$stopRuntime = static function (array $started) use ($runCommand): string {
    $logs = $runCommand(['docker', 'logs', $started['container']]);
    $runCommand(['docker', 'rm', '-f', $started['container']]);
    return trim($logs['stdout'] . "\n" . $logs['stderr']);
};

$waitReady = static function (int $port): void {
    $deadline = microtime(true) + 12;
    while (microtime(true) < $deadline) {
        $body = @file_get_contents('http://127.0.0.1:' . $port . '/static?seq=0', false, stream_context_create([
            'http' => ['timeout' => 1, 'ignore_errors' => true],
        ]));
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (($decoded['workload'] ?? null) === 'static') {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('runtime port ' . $port . ' did not become ready');
};

$runLoad = static function (
    int $port,
    string $workload,
    string $cellId,
    int $concurrency,
    float $duration,
    array $serverRootPids,
    array $postgresRootPids,
    callable $procStats,
    string $serverContainer,
    string $postgresContainer,
    bool $warmup = false,
) use ($root, $waitMs, $productCount, $containerStats): array {
    $laneCount = min(8, $concurrency);
    $baseSlots = intdiv($concurrency, $laneCount);
    $extraSlots = $concurrency % $laneCount;
    $startAt = (int) floor(microtime(true) * 1000) + 350;
    $lanes = [];
    for ($lane = 0; $lane < $laneCount; $lane++) {
        $slots = $baseSlots + ($lane < $extraSlots ? 1 : 0);
        if ($slots < 1) {
            continue;
        }
        $command = [
            'node', $root . '/bin/real-site-load-client.mjs',
            '--port=' . $port,
            '--workload=' . $workload,
            '--cell=' . $cellId . '-lane' . $lane,
            '--concurrency=' . $slots,
            '--duration=' . $duration,
            '--startAt=' . $startAt,
            '--waitMs=' . $waitMs,
            '--productCount=' . $productCount,
            '--checkoutOffset=' . ($lane * 123457),
        ];
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (!is_resource($process)) {
            throw new RuntimeException('cannot start load-client lane');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $lanes[] = ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => '', 'exitCode' => null];
    }

    $baselineDelayMicroseconds = (int) max(0, (($startAt - 1) / 1000 - microtime(true)) * 1_000_000);
    if ($baselineDelayMicroseconds > 0) {
        usleep($baselineDelayMicroseconds);
    }
    $serverStart = $procStats($serverRootPids);
    $postgresStart = $procStats($postgresRootPids);
    $serverContainerStart = $containerStats($serverContainer);
    $postgresContainerStart = $containerStats($postgresContainer);
    $serverPeakRss = 0;
    $postgresPeakRss = 0;
    while (true) {
        $running = false;
        $openPipes = false;
        foreach ($lanes as $index => $lane) {
            foreach ([1, 2] as $pipeIndex) {
                $chunk = stream_get_contents($lane['pipes'][$pipeIndex]);
                if (is_string($chunk)) {
                    if ($pipeIndex === 1) {
                        $lanes[$index]['stdout'] .= $chunk;
                    } else {
                        $lanes[$index]['stderr'] .= $chunk;
                    }
                }
                if (!feof($lane['pipes'][$pipeIndex])) {
                    $openPipes = true;
                }
            }
            $status = proc_get_status($lane['process']);
            if ($status['running']) {
                $running = true;
            } elseif ($lanes[$index]['exitCode'] === null && array_key_exists('exitcode', $status)) {
                $lanes[$index]['exitCode'] = (int) $status['exitcode'];
            }
        }
        $serverNow = $procStats($serverRootPids);
        $postgresNow = $procStats($postgresRootPids);
        $serverPeakRss = max($serverPeakRss, (int) $serverNow['rssBytes']);
        $postgresPeakRss = max($postgresPeakRss, (int) $postgresNow['rssBytes']);
        if (!$running && !$openPipes) {
            $serverEnd = $serverNow;
            $postgresEnd = $postgresNow;
            $serverContainerEnd = $containerStats($serverContainer);
            $postgresContainerEnd = $containerStats($postgresContainer);
            break;
        }
        usleep(100000);
    }

    $results = [];
    $errors = [];
    foreach ($lanes as $index => $lane) {
        fclose($lane['pipes'][1]);
        fclose($lane['pipes'][2]);
        $closeCode = proc_close($lane['process']);
        $exitCode = $lane['exitCode'] ?? $closeCode;
        if ($exitCode !== 0) {
            $errors[] = 'lane ' . $index . ' exit ' . $exitCode . ': ' . trim($lane['stderr']);
            continue;
        }
        $decoded = json_decode($lane['stdout'], true);
        if (!is_array($decoded)) {
            $errors[] = 'lane ' . $index . ' did not return JSON: ' . trim($lane['stderr']) . ' / ' . substr($lane['stdout'], 0, 200);
            continue;
        }
        $results[] = $decoded;
    }
    if ($errors !== []) {
        throw new RuntimeException('load client failed: ' . implode('; ', $errors));
    }

    $latencies = [];
    $statusHistogram = [];
    $completed = 0;
    $successful = 0;
    $transportErrors = 0;
    $invalidResponses = 0;
    $applicationErrors = 0;
    $successfulCheckouts = 0;
    $workloadCounts = [];
    $responseBytes = 0;
    $clientCpuMilliseconds = 0.0;
    $maxLaneCpuUtilization = 0.0;
    $globalStartUnixMs = null;
    $globalEndUnixMs = null;
    $laneWallSeconds = [];
    foreach ($results as $result) {
        foreach ($result['latenciesMs'] as $latency) {
            $latencies[] = (float) $latency;
        }
        foreach ($result['statusHistogram'] as $status => $count) {
            $statusHistogram[$status] = ($statusHistogram[$status] ?? 0) + (int) $count;
        }
        $completed += (int) $result['completedRequests'];
        $successful += (int) $result['successfulRequests'];
        $transportErrors += (int) $result['transportErrors'];
        $invalidResponses += (int) $result['invalidResponses'];
        $applicationErrors += (int) $result['applicationErrors'];
        $successfulCheckouts += (int) ($result['successfulCheckouts'] ?? 0);
        foreach (($result['workloadCounts'] ?? []) as $endpoint => $count) {
            $workloadCounts[$endpoint] = ($workloadCounts[$endpoint] ?? 0) + (int) $count;
        }
        $responseBytes += (int) $result['responseBytes'];
        $clientCpuMilliseconds += (float) $result['clientCpuMilliseconds'];
        $maxLaneCpuUtilization = max($maxLaneCpuUtilization, (float) $result['clientCpuUtilizationPercent']);
        $laneWallSeconds[] = round((float) $result['wallSeconds'], 4);
        $laneStart = (float) $result['startedAtUnixMs'];
        $laneEnd = (float) $result['endedAtUnixMs'];
        $globalStartUnixMs = $globalStartUnixMs === null ? $laneStart : min($globalStartUnixMs, $laneStart);
        $globalEndUnixMs = $globalEndUnixMs === null ? $laneEnd : max($globalEndUnixMs, $laneEnd);
    }
    ksort($statusHistogram);
    $wallSeconds = $globalStartUnixMs !== null && $globalEndUnixMs !== null && $globalEndUnixMs > $globalStartUnixMs
        ? ($globalEndUnixMs - $globalStartUnixMs) / 1000
        : ($laneWallSeconds === [] ? 0.0 : max($laneWallSeconds));

    return [
        'latenciesMs' => $latencies,
        'completedRequests' => $completed,
        'successfulRequests' => $successful,
        'transportErrors' => $transportErrors,
        'invalidResponses' => $invalidResponses,
        'applicationErrors' => $applicationErrors,
        'successfulCheckouts' => $successfulCheckouts,
        'workloadCounts' => $workloadCounts,
        'statusHistogram' => $statusHistogram,
        'responseBytes' => $responseBytes,
        'wallSeconds' => $wallSeconds,
        'clientCpuMilliseconds' => round($clientCpuMilliseconds, 3),
        'clientCpuUtilizationPercent' => $wallSeconds > 0 ? round(($clientCpuMilliseconds / ($wallSeconds * 1000)) * 100, 2) : 0.0,
        'maxLaneCpuUtilizationPercent' => round($maxLaneCpuUtilization, 2),
        'clientLanes' => count($results),
        'laneWallSeconds' => $laneWallSeconds,
        'throughputPerSecond' => $wallSeconds > 0 ? round($successful / $wallSeconds, 2) : 0.0,
        'serverStartStats' => $serverStart,
        'serverEndStats' => $serverEnd,
        'postgresStartStats' => $postgresStart,
        'postgresEndStats' => $postgresEnd,
        'serverContainerStartStats' => $serverContainerStart,
        'serverContainerEndStats' => $serverContainerEnd,
        'postgresContainerStartStats' => $postgresContainerStart,
        'postgresContainerEndStats' => $postgresContainerEnd,
        'serverPeakObservedRssBytes' => max($serverPeakRss, (int) $serverEnd['rssBytes']),
        'postgresPeakObservedRssBytes' => max($postgresPeakRss, (int) $postgresEnd['rssBytes']),
    ];
};

$architectureChecks = static function (string $runtime, array $details, int $workers) use ($baseRuntimeName): array {
    $commands = array_map(static fn(array $row): string => (string) $row['command'], $details);
    $contains = static function (string $needle) use ($commands): bool {
        foreach ($commands as $command) {
            if (str_contains($command, $needle)) {
                return true;
            }
        }
        return false;
    };
    $countContains = static function (string $needle) use ($commands): int {
        $count = 0;
        foreach ($commands as $command) {
            if (str_contains($command, $needle)) {
                $count++;
            }
        }
        return $count;
    };
    return match ($baseRuntimeName($runtime)) {
        'fpm-pdo', 'kaly-fpm-pdo' => [
            'phpFpmMasterPresent' => $contains('php-fpm: master process'),
            'phpFpmWorkerCountExact' => $countContains('php-fpm: pool www') === $workers,
            'nginxWorkerPresent' => $contains('nginx: worker process'),
        ],
        'bootgly-pdo' => [
            'workerProcessCountExact' => count($details) === $workers + 1,
            'bootglyCommandPresent' => $contains('servers/bootgly.php') || $contains('Bootgly_HTTP_Server: master process'),
        ],
        'amphp-pdo', 'amphp-kinetis' => [
            'singlePhpProcess' => count($details) === 1,
            'amphpCommandPresent' => $contains('servers/amphp.php'),
        ],
        'hibla' => [
            'singlePhpProcess' => count($details) === 1,
            'hiblaCommandPresent' => $contains('servers/hibla.php'),
        ],
        'kaly-hibla-pdo', 'kaly-hibla-pg' => [
            'singlePhpProcess' => count($details) === 1,
            'hiblaKalyCommandPresent' => $contains('servers/hibla-kaly.php'),
        ],
        default => [],
    };
};

$dependencyVersions = [];
$trackedDependencies = ['bootgly/bootgly', 'amphp/http-server', 'amphp/amp', 'revolt/event-loop', 'kinetis/persistence', 'hiblaphp/http-server', 'hiblaphp/postgres', 'hiblaphp/event-loop', 'lekoala/kaly', 'lekoala/kaly-di', 'lekoala/kaly-contracts', 'nyholm/psr7'];
foreach ([$experiment . '/composer.lock', $experiment . '/kaly-app/composer.lock'] as $lockFile) {
    $lock = json_decode((string) file_get_contents($lockFile), true);
    foreach ($lock['packages'] ?? [] as $package) {
        if (in_array($package['name'], $trackedDependencies, true)) {
            $dependencyVersions[$package['name']] = [
                'version' => $package['version'],
                'reference' => $package['source']['reference'] ?? $package['dist']['reference'] ?? null,
            ];
        }
    }
}
ksort($dependencyVersions);
$phpVersion = trim($runCommand(['docker', 'run', '--rm', $image, 'php', '-r', 'echo PHP_VERSION;'])['stdout']);
$nginxVersion = trim($runCommand(['docker', 'run', '--rm', $image, 'nginx', '-v'])['stderr']);
$imageId = trim($runCommand(['docker', 'image', 'inspect', '--format', '{{.Id}}', $image])['stdout']);

$runtimeWorkerCounts = [];
foreach ($runtimeNames as $runtimeName) {
    $runtimeWorkerCounts[$runtimeName] = $explicitWorkerCount($runtimeName) ?? match ($baseRuntimeName($runtimeName)) {
        'fpm-pdo', 'kaly-fpm-pdo' => $fpmWorkers,
        'bootgly-pdo' => $bootglyWorkers,
        default => 1,
    };
}

$samples = [];
$nextPort = $basePort;
$portAvailable = static function (int $port): bool {
    $socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    if (!$socket instanceof Socket) {
        return false;
    }
    $available = @socket_bind($socket, '127.0.0.1', $port);
    socket_close($socket);
    return $available;
};
$startedAt = gmdate(DATE_ATOM);
foreach (range(1, $repetitions) as $repetition) {
    $runtimeOffset = ($repetition - 1) % count($runtimeNames);
    $runtimeOrder = array_merge(array_slice($runtimeNames, $runtimeOffset), array_slice($runtimeNames, 0, $runtimeOffset));
    foreach ($workloads as $workload) {
        foreach ($concurrencies as $concurrency) {
            foreach ($runtimeOrder as $runtime) {
                $port = $nextPort++;
                while (!$portAvailable($port)) {
                    $port = $nextPort++;
                }
                if ($nextPort > $basePort + 830) {
                    $nextPort = $basePort;
                }
                $cell = 'r' . $repetition . '-' . $workload . '-c' . $concurrency . '-' . $runtime;
                $resetFixture();
                $failure = null;
                $logs = '';
                try {
                    $workerCount = $explicitWorkerCount($runtime) ?? match ($baseRuntimeName($runtime)) {
                        'fpm-pdo', 'kaly-fpm-pdo' => $fpmWorkers,
                        'bootgly-pdo' => $bootglyWorkers,
                        default => 1,
                    };
                    $started = $startRuntime($runtime, $port, $workerCount, $pool);
                    try {
                        $waitReady($port);
                        $runLoad($port, $workload, $cell . '-warmup', $concurrency, 0.35, [$started['rootPid']], [$postgresRootPid], $procStats, $started['container'], $postgresContainer, true);
                        $resetFixture();

                        $load = $runLoad($port, $workload, $cell, $concurrency, $durationSeconds, [$started['rootPid']], [$postgresRootPid], $procStats, $started['container'], $postgresContainer);
                        $details = $treeDetails([$started['rootPid']]);
                        $architecture = $architectureChecks($runtime, $details, $workerCount);
                        $counts = $fixtureCounts();
                        $connections = $databaseConnections((float) $started['startedAtUnix']);
                        $expectedWriteRows = match ($workload) {
                            'write' => $load['successfulRequests'],
                            'checkout', 'mixed' => $load['successfulCheckouts'],
                            default => 0,
                        };
                        $expectedLinesPerOrder = $workload === 'write' ? 1 : (in_array($workload, ['checkout', 'mixed'], true) ? 2 : 0);
                        $expectedStockUnits = in_array($workload, ['checkout', 'mixed'], true) ? 3 * $load['successfulCheckouts'] : 0;
                        $externalExact = $counts['orders'] === $expectedWriteRows
                            && $counts['orderLines'] === $expectedWriteRows * $expectedLinesPerOrder
                            && $counts['invalidOrders'] === 0
                            && $counts['invalidOrderLines'] === 0
                            && $counts['ordersWithoutExactlyOneLine'] === 0
                            && $counts['stockUnitsDecremented'] === $expectedStockUnits
                            && $counts['expectedStockUnitsDecremented'] === $expectedStockUnits;
                        $onlyHttp200 = count($load['statusHistogram']) === 1 && array_key_exists('200', $load['statusHistogram']);
                        $responsesExact = $load['completedRequests'] > 0
                            && $load['completedRequests'] === $load['successfulRequests']
                            && $load['transportErrors'] === 0
                            && $load['invalidResponses'] === 0
                            && $load['applicationErrors'] === 0
                            && $onlyHttp200;
                        $architectureExact = !in_array(false, $architecture, true);
                        $latencies = $load['latenciesMs'];
                        $sample = [
                            'runtime' => $runtime,
                            'workload' => $workload,
                            'concurrency' => $concurrency,
                            'repetition' => $repetition,
                            'port' => $port,
                            'poolWidth' => in_array($baseRuntimeName($runtime), ['amphp-kinetis', 'hibla', 'kaly-hibla-pg'], true) ? $pool : null,
                            'phpWorkers' => $workerCount,
                            'correct' => $responsesExact && $externalExact && $architectureExact,
                            'validation' => [
                                'responsesExact' => $responsesExact,
                                'externalWriteRowsExact' => $externalExact,
                                'architectureExact' => $architectureExact,
                                'architecture' => $architecture,
                                'clientCeilingRisk' => $load['maxLaneCpuUtilizationPercent'] >= 85.0 || ($load['clientCpuUtilizationPercent'] / $hostCpuCount) >= 75.0,
                                'clientHostCpuUtilizationPercent' => round($load['clientCpuUtilizationPercent'] / $hostCpuCount, 2),
                            ],
                            'load' => array_diff_key($load, array_flip(['latenciesMs', 'serverStartStats', 'serverEndStats', 'postgresStartStats', 'postgresEndStats', 'serverContainerStartStats', 'serverContainerEndStats', 'postgresContainerStartStats', 'postgresContainerEndStats'])),
                            'latency' => $latencySummary($latencies),
                            'server' => [
                                'cpuMilliseconds' => $containerCpuMsDelta($load['serverContainerEndStats'], $load['serverContainerStartStats']) ?? $cpuMsDelta($load['serverEndStats'], $load['serverStartStats']),
                                'cpuMillisecondsFallbackProc' => $cpuMsDelta($load['serverEndStats'], $load['serverStartStats']),
                                'cgroupMemoryPeakBytes' => $load['serverContainerEndStats']['memoryPeakBytes'],
                                'cgroupMemoryEndBytes' => $load['serverContainerEndStats']['memoryCurrentBytes'],
                                'peakObservedRssBytes' => $load['serverPeakObservedRssBytes'],
                                'endRssBytes' => $load['serverEndStats']['rssBytes'],
                                'processCountAtEnd' => $load['serverEndStats']['processes'],
                                'processes' => $details,
                            ],
                            'postgres' => [
                                'cpuMilliseconds' => $containerCpuMsDelta($load['postgresContainerEndStats'], $load['postgresContainerStartStats']) ?? $cpuMsDelta($load['postgresEndStats'], $load['postgresStartStats']),
                                'cpuMillisecondsFallbackProc' => $cpuMsDelta($load['postgresEndStats'], $load['postgresStartStats']),
                                'cgroupMemoryEndBytes' => $load['postgresContainerEndStats']['memoryCurrentBytes'],
                                'peakObservedRssBytes' => $load['postgresPeakObservedRssBytes'],
                                'endRssBytes' => $load['postgresEndStats']['rssBytes'],
                            ],
                            'externalState' => $counts,
                            'databaseConnectionsAtEnd' => $connections,
                            'failure' => null,
                        ];
                    } finally {
                        $logs = $stopRuntime($started);
                    }
                } catch (Throwable $throwable) {
                    $failure = ['message' => $throwable->getMessage(), 'exceptionClass' => $throwable::class];
                    $sample = [
                        'runtime' => $runtime,
                        'workload' => $workload,
                        'concurrency' => $concurrency,
                        'repetition' => $repetition,
                        'port' => $port,
                        'poolWidth' => in_array($baseRuntimeName($runtime), ['amphp-kinetis', 'hibla', 'kaly-hibla-pg'], true) ? $pool : null,
                        'phpWorkers' => $workerCount,
                        'correct' => false,
                        'failure' => $failure,
                    ];
                }
                if ($logs !== '') {
                    $sample['serverLogTail'] = substr($logs, -2000);
                }
                $samples[] = $sample;
                fwrite(STDOUT, ($sample['correct'] ? 'ok' : 'FAIL') . ' ' . $cell . "\n");
            }
        }
    }
}

$artifact = [
    'suite' => $suite,
    'phase' => $phase,
    'generatedAt' => gmdate(DATE_ATOM),
    'startedAt' => $startedAt,
    'measurementModel' => [
        'clients' => 'closed-loop keep-alive HTTP slots outside the measured server container; synchronized lane start; exact response validation for every response',
        'serverCpu' => 'cgroup v2 cpu.stat usage_usec for the measured runtime container, with coarse /proc jiffies retained as fallback; includes nginx and PHP-FPM for fpm-pdo and kaly-fpm-pdo; baseline is one millisecond before the synchronized load start',
        'postgresCpu' => 'cgroup v2 cpu.stat usage_usec for the shared PostgreSQL container',
        'memory' => 'cgroup memory.current plus lifetime memory.peak for fresh server containers, and peak observed process-tree RSS from 100 ms samples; PostgreSQL memory is cumulative shared-service evidence, not sample attribution',
        'topology' => 'server runtime in a Docker container on the host network; load client on host; PostgreSQL 18.7 in a separate container on the same host; mutable writes are truncated, product stock/catalog rows are rebuilt deterministically, statistics are analyzed and a checkpoint is taken outside the measured window before each sample',
        'pdoConnectionReuse' => 'database workloads reuse one PDO object in persistent workers; php-fpm uses PDO persistent connections so connection establishment is outside the measured per-request mechanism; the Kaly PDO adapter is lazy and static responses do not open PDO',
    ],
    'environment' => [
        'php' => $phpVersion,
        'nginx' => $nginxVersion,
        'postgres' => $postgresVersion,
        'image' => $image,
        'imageId' => $imageId,
        'dependencies' => $dependencyVersions,
        'clockTicksPerSecond' => $clockTick,
        'hostCpuCount' => $hostCpuCount,
        'kernel' => php_uname('r'),
        'node' => trim($runCommand(['node', '--version'])['stdout']),
    ],
    'configuration' => [
        'runtimes' => $runtimeNames,
        'workloads' => $workloads,
        'concurrencies' => $concurrencies,
        'durationSeconds' => $durationSeconds,
        'repetitions' => $repetitions,
        'phpWorkers' => $runtimeWorkerCounts,
        'serverCpus' => $serverCpus === '' ? null : $serverCpus,
        'asyncPoolWidth' => $pool,
        'basePort' => $basePort,
        'waitMs' => $waitMs,
        'productCount' => $productCount,
        'writeStatementsPerRequest' => 2,
        'transactionControlStatementsPerWrite' => 2,
        'checkoutStatementsPerRequest' => 5,
        'transactionControlStatementsPerCheckout' => 2,
        'mixedRequestDistribution' => ['read' => 60, 'catalog' => 20, 'report' => 10, 'checkout' => 10],
        'catalogRowsPerResponse' => 20,
        'reportRowsPerResponse' => 20,
        'checkoutLinesPerOrder' => 2,
        'amphpTcpNoDelay' => true,
        'hiblaStatementCache' => true,
        'cliOpcacheEnabled' => true,
        'jit' => 'disabled',
        'zendAssertions' => '-1',
    ],
    'samples' => $samples,
];

if (!is_dir(dirname($out)) && !mkdir(dirname($out), 0777, true)) {
    throw new RuntimeException('cannot create artifact directory');
}
$encoded = json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($encoded === false || file_put_contents($out, $encoded . "\n") === false) {
    throw new RuntimeException('cannot write artifact ' . $out);
}
echo 'wrote ' . $out . "\n";
