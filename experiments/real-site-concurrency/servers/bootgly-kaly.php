<?php

declare(strict_types=1);

$options = getopt('', ['port::', 'workers::']);
$port = (int) ($options['port'] ?? 0);
$workers = max(1, (int) ($options['workers'] ?? 1));
if ($port <= 0 || $port > 65535) {
    fwrite(STDERR, "usage: php servers/bootgly-kaly.php --port=<port> [--workers=1]\n");
    exit(2);
}

$storage = sys_get_temp_dir() . '/real-site-bootgly-kaly-' . getmypid();
if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
    fwrite(STDERR, 'unable to create Bootgly storage directory' . PHP_EOL);
    exit(2);
}
define('BOOTGLY_STORAGE_BASE', $storage);

putenv('RS_KALY_DB_DRIVER=pdo');

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/kaly-app/vendor/autoload.php';

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Kaly\Core\App;
use Nyholm\Psr7\ServerRequest;

$app = App::default(dirname(__DIR__) . '/kaly-app')->boot();

$server = new HTTP_Server_CLI(Modes::Foreground);
$server->configure(new HTTP_Server_CLI\Configs(
    host: '127.0.0.1',
    port: $port,
    workers: $workers,
    protocols: Protocols::HTTP1,
    connectionIdleTimeout: 0,
));

$server->on(Events::RequestReceived, static function (Request $Request, Response $Response, Router $Router) use ($app): Generator {
    $handler = static function (Request $Request, Response $Response) use ($app): Response {
        try {
            $query = [];
            parse_str($Request->query, $query);
            $cookies = [];
            foreach (explode(';', (string) $Request->Header->get('cookie')) as $part) {
                $pair = explode('=', trim($part), 2);
                if (count($pair) === 2 && $pair[0] !== '') {
                    $cookies[$pair[0]] = urldecode($pair[1]);
                }
            }
            $version = preg_replace('#^HTTP/#i', '', $Request->protocol);
            $psrRequest = new ServerRequest(
                $Request->method,
                $Request->URI,
                $Request->headers,
                $Request->Body->raw,
                is_string($version) ? $version : '1.1',
                [
                    'REQUEST_METHOD' => $Request->method,
                    'REQUEST_URI' => $Request->URI,
                    'SERVER_PROTOCOL' => $Request->protocol,
                    'REMOTE_ADDR' => $Request->peer,
                ],
            );
            $psrRequest = $psrRequest->withQueryParams($query)->withCookieParams($cookies);
            $psrResponse = $app->handle($psrRequest);

            $Response->code($psrResponse->getStatusCode());
            foreach ($psrResponse->getHeaders() as $name => $values) {
                if (in_array(strtolower((string) $name), ['content-length', 'connection'], true)) {
                    continue;
                }
                foreach ($values as $value) {
                    $Response->Header->set((string) $name, (string) $value);
                }
            }
            return $Response->send((string) $psrResponse->getBody());
        } catch (Throwable $failure) {
            $Response->code(500);
            $Response->Header->set('content-type', 'application/json');
            return $Response->send(json_encode(['error' => $failure->getMessage()], JSON_UNESCAPED_SLASHES));
        }
    };
    yield $Router->route('/*', $handler);
});

$server->start();
