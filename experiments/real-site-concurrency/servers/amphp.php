<?php

declare(strict_types=1);

$options = getopt('', ['port::', 'driver::', 'pool::']);
$port = (int) ($options['port'] ?? 0);
$driver = (string) ($options['driver'] ?? 'kinetis');
$pool = max(1, (int) ($options['pool'] ?? 32));
if ($port <= 0 || $port > 65535 || !in_array($driver, ['pdo', 'kinetis'], true)) {
    fwrite(STDERR, "usage: php servers/amphp.php --port=<port> --driver=pdo|kinetis [--pool=32]\n");
    exit(2);
}

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/pdo-workloads.php';

use Amp\Http\HttpStatus;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\Socket\ResourceServerSocketFactory;
use Kinetis\Persistence\ConnectionOptions;
use Kinetis\Persistence\Driver\PgsqlAsyncClient;
use Psr\Log\NullLogger;
use function Amp\trapSignal;

$host = getenv('RS_DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('RS_DB_PORT') ?: 55432);
$database = getenv('RS_DB_NAME') ?: 'heavy_world_test';
$user = getenv('RS_DB_USER') ?: 'heavy';
$password = getenv('RS_DB_PASSWORD') ?: 'heavy';

$pdo = null;
$kinetis = null;
if ($driver === 'kinetis') {
    $kinetis = new PgsqlAsyncClient($host, $user, $password, $database, $dbPort, new ConnectionOptions(maxConnections: $pool));
}

/** @param array<string,string> $query @return array<string,mixed> */
$handleKinetis = static function (PgsqlAsyncClient $db, string $workload, array $query): array {
    $sequence = (int) ($query['seq'] ?? 0);
    if ($workload === 'static') {
        return ['workload' => 'static', 'sequence' => $sequence];
    }
    $id = max(1, (int) ($query['id'] ?? 1));
    if ($workload === 'read' || $workload === 'wait') {
        if ($workload === 'read') {
            $result = $db->execute('SELECT id, sku, name, price_minor FROM real_site.rs_products WHERE id = ?', [$id]);
        } else {
            $waitMs = max(0, (int) ($query['ms'] ?? 50));
            $result = $db->execute('SELECT id, sku, name, price_minor, pg_sleep(?) FROM real_site.rs_products WHERE id = ?', [$waitMs / 1000, $id]);
        }
        $row = $result->fetchRow();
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
        $transaction = $db->beginTransaction();
        try {
            $inserted = $transaction->execute(
                'INSERT INTO real_site.rs_orders (reference, username, organization, status, total_minor, created_at) VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
                [$reference, $username, $organization, 'pending', 1234, '2026-01-01 00:00:00+00'],
            );
            $row = $inserted->fetchRow();
            $orderId = (int) ($row['id'] ?? 0);
            $transaction->execute(
                'INSERT INTO real_site.rs_order_lines (order_id, sku, quantity, unit_price_minor) VALUES (?, ?, ?, ?)',
                [$orderId, 'real-site-product-1', 2, 617],
            );
            $transaction->commit();
        } catch (Throwable $failure) {
            if ($transaction->isActive()) {
                $transaction->rollback();
            }
            throw $failure;
        }
        return ['workload' => 'write', 'sequence' => $sequence, 'orderId' => $orderId, 'reference' => $reference];
    }
    throw new InvalidArgumentException('unknown workload ' . $workload);
};

$jsonResponse = static function (int $status, array $payload): Response {
    $response = new Response($status, [], json_encode($payload, JSON_UNESCAPED_SLASHES));
    $response->replaceHeaders(['content-type' => 'application/json']);
    return $response;
};

$logger = new NullLogger();
$server = new SocketHttpServer($logger, new ResourceServerSocketFactory(), new SocketClientFactory($logger));
$server->expose('127.0.0.1:' . $port, (new BindContext())->withTcpNoDelay());
$server->start(new class($driver, $handleKinetis, $kinetis, $pdo, $jsonResponse) implements RequestHandler {
    /**
     * @param Closure(PgsqlAsyncClient,string,array<string,string>):array<string,mixed> $handleKinetis
     * @param Closure(int,array<string,mixed>):Response $jsonResponse
     */
    public function __construct(
        private readonly string $driver,
        private readonly Closure $handleKinetis,
        private readonly ?PgsqlAsyncClient $kinetis,
        private ?PDO $pdo,
        private readonly Closure $jsonResponse,
    ) {}

    public function handleRequest(Request $request): Response
    {
        try {
            $path = $request->getUri()->getPath();
            $workload = trim($path, '/') ?: 'static';
            $query = [];
            parse_str($request->getUri()->getQuery(), $query);
            $query = array_map('strval', $query);
            if ($this->driver === 'pdo') {
                $payload = $workload === 'static'
                    ? realSiteHandlePdo(null, $workload, $query)
                    : realSiteHandlePdo($this->pdo ??= realSitePdo(false), $workload, $query);
            } else {
                if ($this->kinetis === null) {
                    throw new RuntimeException('Kinetis client is not initialized');
                }
                $payload = ($this->handleKinetis)($this->kinetis, $workload, $query);
            }
            return ($this->jsonResponse)(HttpStatus::OK, $payload);
        } catch (Throwable $failure) {
            return ($this->jsonResponse)(HttpStatus::INTERNAL_SERVER_ERROR, ['error' => $failure->getMessage()]);
        }
    }
}, new DefaultErrorHandler());

trapSignal([SIGHUP, SIGINT, SIGQUIT, SIGTERM]);
$server->stop();
$kinetis?->close();
