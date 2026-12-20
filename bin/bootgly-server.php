<?php

declare(strict_types=1);

$options = getopt('', ['backend::', 'port::']);
$backend = (string) ($options['backend'] ?? 'poll');
$port = (int) ($options['port'] ?? 0);
if (!in_array($backend, ['select', 'poll'], true) || $port <= 0 || $port > 65535) {
    fwrite(STDERR, "usage: php bin/bootgly-server.php --backend=select|poll --port=<port>\n");
    exit(2);
}

$storage = sys_get_temp_dir() . '/bootgly-concurrency-' . getmypid();
if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
    fwrite(STDERR, 'unable to create Bootgly storage directory: ' . $storage . PHP_EOL);
    exit(2);
}
define('BOOTGLY_STORAGE_BASE', $storage);

require dirname(__DIR__) . '/experiments/bootgly-concurrency/vendor/autoload.php';

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;

$server = new HTTP_Server_CLI(Modes::Foreground);

if ($backend === 'select') {
    // Bootgly 1.5.3 auto-selects Io\Poll whenever PHP 8.6 provides it and has
    // no configuration switch for Select. Its event loop is a public static,
    // so replace it before workers fork; only the protected Connections owner
    // needs reflection. This is a runtime control, not an upstream patch.
    $property = new ReflectionProperty(TCP_Server_CLI::class, 'Connections');
    $connections = $property->getValue($server);
    TCP_Server_CLI::$Event = new Select($connections);
}

$server->configure(new HTTP_Server_CLI\Configs(
    host: '127.0.0.1',
    port: $port,
    workers: 1,
    protocols: Protocols::HTTP1,
    connectionIdleTimeout: 0,
));

$server->on(Events::RequestReceived, static function (Request $Request, Response $Response, Router $Router): Generator {
    yield $Router->route('/__bootgly-meta', static function (Request $Request, Response $Response): Response {
        $event = TCP_Server_CLI::$Event;
        $kernel = $event instanceof Poll && $event->Backend !== null ? $event->Backend->name : null;
        $usage = getrusage();
        $cpuMs = ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000;

        return $Response->send(body: json_encode([
            'loop' => $event::class,
            'kernel' => $kernel,
            'workerPid' => getmypid(),
            'workerCpuMs' => round($cpuMs, 3),
            'workerMemoryBytes' => memory_get_usage(false),
            'workerMemoryAllocatedBytes' => memory_get_usage(true),
            'workerPeakMemoryBytes' => memory_get_peak_usage(false),
            'workerPeakMemoryAllocatedBytes' => memory_get_peak_usage(true),
        ], JSON_UNESCAPED_SLASHES));
    });
    yield $Router->route('/*', static fn (Request $Request, Response $Response): Response => $Response->send(body: $Request->URI));
});

$server->start();
