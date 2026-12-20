<?php

declare(strict_types=1);

$options = getopt('', ['port::', 'pool::']);
$port = (int) ($options['port'] ?? 0);
$pool = max(1, (int) ($options['pool'] ?? 32));
if ($port <= 0 || $port > 65535) {
    fwrite(STDERR, "usage: php servers/hibla.php --port=<port> [--pool=32]\n");
    exit(2);
}

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/pdo-workloads.php';

use Hibla\HttpServer\HttpServer;
use Hibla\HttpServer\Message\Request;
use Hibla\HttpServer\Message\Response;
use Hibla\Postgres\PostgresClient;
use function Hibla\await;

$host = getenv('RS_DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('RS_DB_PORT') ?: 55432);
$database = getenv('RS_DB_NAME') ?: 'heavy_world_test';
$user = getenv('RS_DB_USER') ?: 'heavy';
$password = getenv('RS_DB_PASSWORD') ?: 'heavy';
$uriHost = str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host;
$uri = 'postgresql://' . rawurlencode($user) . ':' . rawurlencode($password) . '@' . $uriHost . ':' . $dbPort . '/' . rawurlencode($database);
$db = new PostgresClient($uri, maxConnections: $pool, enableStatementCache: true);

/** @param array<string,string> $query @return array<string,mixed> */
$handle = static function (string $workload, array $query) use ($db): array {
    $sequence = (int) ($query['seq'] ?? 0);
    if ($workload === 'static') {
        return ['workload' => 'static', 'sequence' => $sequence];
    }
    $id = max(1, (int) ($query['id'] ?? 1));
    if ($workload === 'read' || $workload === 'wait') {
        if ($workload === 'read') {
            $row = await($db->fetchOne('SELECT id, sku, name, price_minor FROM real_site.rs_products WHERE id = ?', [$id]));
        } else {
            $waitMs = max(0, (int) ($query['ms'] ?? 50));
            $row = await($db->fetchOne('SELECT id, sku, name, price_minor, pg_sleep(?) FROM real_site.rs_products WHERE id = ?', [$waitMs / 1000, $id]));
        }
        if (!is_array($row)) {
            throw new RuntimeException('missing product ' . $id);
        }
        unset($row['pg_sleep']);
        $payload = ['workload' => $workload, 'sequence' => $sequence, 'row' => realSiteNormalizeProductRow($row)];
        if ($workload === 'wait') {
            $payload['waitMs'] = $waitMs;
        }
        return $payload;
    }
    if ($workload === 'write') {
        $reference = (string) ($query['ref'] ?? '');
        if ($reference === '') {
            throw new InvalidArgumentException('missing write reference');
        }
        $username = ($sequence % 2) === 0 ? 'user-a' : 'user-b';
        $organization = ($sequence % 2) === 0 ? 'org-a' : 'org-b';
        $result = await($db->transaction(static function ($transaction) use ($reference, $username, $organization) {
            $row = await($transaction->fetchOne(
                'INSERT INTO real_site.rs_orders (reference, username, organization, status, total_minor, created_at) VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
                [$reference, $username, $organization, 'pending', 1234, '2026-01-01 00:00:00+00'],
            ));
            $orderId = (int) ($row['id'] ?? 0);
            await($transaction->execute(
                'INSERT INTO real_site.rs_order_lines (order_id, sku, quantity, unit_price_minor) VALUES (?, ?, ?, ?)',
                [$orderId, 'real-site-product-1', 2, 617],
            ));
            return ['orderId' => $orderId, 'reference' => $reference];
        }));
        return ['workload' => 'write', 'sequence' => $sequence] + $result;
    }
    throw new InvalidArgumentException('unknown workload ' . $workload);
};

HttpServer::create('127.0.0.1:' . $port)
    ->withoutLogging()
    ->onRequest(static function (Request $request) use ($handle): Response {
        try {
            $path = (string) parse_url($request->uri, PHP_URL_PATH);
            $workload = trim($path, '/') ?: 'static';
            $query = [];
            parse_str((string) parse_url($request->uri, PHP_URL_QUERY), $query);
            $payload = $handle($workload, array_map('strval', $query));
            return new Response(200, ['content-type' => 'application/json'], json_encode($payload, JSON_UNESCAPED_SLASHES));
        } catch (Throwable $failure) {
            return new Response(500, ['content-type' => 'application/json'], json_encode(['error' => $failure->getMessage()], JSON_UNESCAPED_SLASHES));
        }
    })
    ->start();
