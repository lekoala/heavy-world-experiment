<?php

declare(strict_types=1);

$options = getopt('', ['port::', 'workers::']);
$port = (int) ($options['port'] ?? 0);
$workers = max(1, (int) ($options['workers'] ?? 1));
if ($port <= 0 || $port > 65535) {
    fwrite(STDERR, "usage: php servers/bootgly.php --port=<port> [--workers=1]\n");
    exit(2);
}

$storage = sys_get_temp_dir() . '/real-site-bootgly-' . getmypid();
if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
    fwrite(STDERR, 'unable to create Bootgly storage directory' . PHP_EOL);
    exit(2);
}
define('BOOTGLY_STORAGE_BASE', $storage);

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/pdo-workloads.php';

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;

$server = new HTTP_Server_CLI(Modes::Foreground);
$server->configure(new HTTP_Server_CLI\Configs(
    host: '127.0.0.1',
    port: $port,
    workers: $workers,
    protocols: Protocols::HTTP1,
    connectionIdleTimeout: 0,
));

$pdo = null;
$server->on(Events::RequestReceived, static function (Request $Request, Response $Response, Router $Router) use (&$pdo): Generator {
    $handler = static function (Request $Request, Response $Response) use (&$pdo): Response {
        try {
            $path = (string) parse_url($Request->URI, PHP_URL_PATH);
            $workload = trim($path, '/');
            if ($workload === '') {
                $workload = 'static';
            }
            $query = [];
            parse_str($Request->query, $query);
            $query = array_map('strval', $query);
            $payload = $workload === 'static'
                ? realSiteHandlePdo(null, $workload, $query)
                : realSiteHandlePdo($pdo ??= realSitePdo(false), $workload, $query);
            return $Response->send(body: json_encode($payload, JSON_UNESCAPED_SLASHES));
        } catch (Throwable $failure) {
            $Response->code(500);
            return $Response->send(body: json_encode(['error' => $failure->getMessage()], JSON_UNESCAPED_SLASHES));
        }
    };
    yield $Router->route('/*', $handler);
});

$server->start();
