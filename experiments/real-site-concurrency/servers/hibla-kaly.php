<?php

declare(strict_types=1);

$options = getopt('', ['port::', 'pool::', 'driver::']);
$port = (int) ($options['port'] ?? 0);
$pool = max(1, (int) ($options['pool'] ?? 32));
$driver = (string) ($options['driver'] ?? 'hibla');
if ($port <= 0 || $port > 65535 || !in_array($driver, ['pdo', 'hibla'], true)) {
    fwrite(STDERR, "usage: php servers/hibla-kaly.php --port=<port> [--pool=32] [--driver=hibla|pdo]\n");
    exit(2);
}

putenv('RS_KALY_DB_DRIVER=' . $driver);
putenv('RS_DB_POOL=' . $pool);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/kaly-app/vendor/autoload.php';

use Hibla\HttpServer\HttpServer;
use Hibla\HttpServer\Message\Request;
use Hibla\HttpServer\Message\Response;
use Kaly\Core\App;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;

use function Hibla\await;

$app = App::default(dirname(__DIR__) . '/kaly-app')->boot();

$psrResponseToHibla = static function (ResponseInterface $psrResponse): Response {
    return new Response(
        $psrResponse->getStatusCode(),
        $psrResponse->getHeaders(),
        (string) $psrResponse->getBody(),
    );
};

HttpServer::create('127.0.0.1:' . $port)
    ->withoutLogging()
    ->onRequest(static function (Request $request) use ($app, $psrResponseToHibla): Response {
        try {
            $body = await($request->getBufferedBody());
            $query = [];
            parse_str((string) parse_url($request->uri, PHP_URL_QUERY), $query);
            $cookies = [];
            foreach (explode(';', $request->getHeaderLine('cookie')) as $part) {
                $pair = explode('=', trim($part), 2);
                if (count($pair) === 2 && $pair[0] !== '') {
                    $cookies[$pair[0]] = urldecode($pair[1]);
                }
            }
            $psrRequest = new ServerRequest(
                $request->method,
                $request->uri,
                $request->headers,
                $body,
                $request->protocolVersion,
                $request->serverParams,
            );
            $psrRequest = $psrRequest->withQueryParams($query)->withCookieParams($cookies);
            return $psrResponseToHibla($app->handle($psrRequest));
        } catch (Throwable $failure) {
            return new Response(
                500,
                ['content-type' => 'application/json'],
                json_encode(['error' => $failure->getMessage()], JSON_UNESCAPED_SLASHES),
            );
        }
    })
    ->start();
