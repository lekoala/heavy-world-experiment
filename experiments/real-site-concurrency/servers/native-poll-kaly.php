<?php

declare(strict_types=1);

use Io\Poll\Event as PollEvent;
use Kaly\Core\App;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;

$options = getopt('', ['port::', 'max-clients::', 'idle-timeout::', 'send-buffer::']);
$port = (int) ($options['port'] ?? 0);
$maxClients = max(1, (int) ($options['max-clients'] ?? 256));
$idleTimeout = (float) ($options['idle-timeout'] ?? 30.0);
$sendBuffer = max(0, (int) ($options['send-buffer'] ?? 0));
if ($port <= 0 || $port > 65535) {
    fwrite(STDERR, "usage: php servers/native-poll-kaly.php --port=<port> [--max-clients=256] [--idle-timeout=30] [--send-buffer=0]\n");
    exit(2);
}
if (!class_exists('Io\\Poll\\Context')) {
    fwrite(STDERR, "Io\\Poll requires a PHP runtime providing the native poll API\n");
    exit(2);
}

require dirname(__DIR__) . '/kaly-app/vendor/autoload.php';

putenv('RS_KALY_DB_DRIVER=pdo');
$app = App::default(dirname(__DIR__) . '/kaly-app')->boot();

final class NativePollIoStats
{
    public int $writeCalls = 0;
    public int $blockedWrites = 0;
    public int $partialWrites = 0;
    public int $writtenBytes = 0;
}

final class NativePollClient
{
    /** @var resource */
    public mixed $stream;
    public ?\Io\Poll\Watcher $watcher = null;
    public string $input = '';
    public string $output = '';
    public bool $closeAfterWrite = false;
    public bool $readClosed = false;
    public int $requests = 0;
    public float $lastActivity;

    /** @param resource $stream */
    public function __construct(mixed $stream)
    {
        $this->stream = $stream;
        $this->lastActivity = microtime(true);
    }
}

$listener = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error);
if ($listener === false) {
    throw new RuntimeException('cannot listen on port ' . $port . ': ' . $error);
}
stream_set_blocking($listener, false);

$context = new \Io\Poll\Context(\Io\Poll\Backend::Epoll->isAvailable() ? \Io\Poll\Backend::Epoll : \Io\Poll\Backend::Poll);
$ioStats = new NativePollIoStats();
/** @var array<int,NativePollClient> $clients */
$clients = [];
$listenerWatcher = $context->add(new StreamPollHandle($listener), [PollEvent::Read], 'listener');

fwrite(STDOUT, json_encode(['event' => 'listening', 'port' => $port, 'backend' => $context->getBackend()->name]) . "\n");

while (true) {
    $events = $context->wait(\Time\Duration::fromMilliseconds(100));
    foreach ($events as $watcher) {
        if ($watcher === $listenerWatcher) {
            acceptNativePollClients($listener, $context, $clients, $maxClients, $sendBuffer);
            continue;
        }

        $client = $watcher->getData();
        if (!$client instanceof NativePollClient) {
            continue;
        }
        $id = (int) $client->stream;
        if (!isset($clients[$id])) {
            continue;
        }

        if ($watcher->hasTriggered(PollEvent::Error) || $watcher->hasTriggered(PollEvent::HangUp)) {
            closeNativePollClient($clients, $client);
            continue;
        }
        if ($watcher->hasTriggered(PollEvent::Read)) {
            readNativePollClient($client);
            processNativePollRequests($client, $app, $ioStats);
        }
        if (isset($clients[$id]) && $watcher->hasTriggered(PollEvent::Write)) {
            flushNativePollClient($client, $ioStats);
            if ($client->output === '') {
                processNativePollRequests($client, $app, $ioStats);
            }
        }
        if (!isset($clients[$id])) {
            continue;
        }
        if ($client->output === '' && ($client->closeAfterWrite || $client->readClosed)) {
            closeNativePollClient($clients, $client);
            continue;
        }
        updateNativePollWatcher($client);
    }

    $now = microtime(true);
    foreach ($clients as $client) {
        if ($client->output === '' && $now - $client->lastActivity > $idleTimeout) {
            closeNativePollClient($clients, $client);
        }
    }
}

/** @param resource $listener @param array<int,NativePollClient> $clients */
function acceptNativePollClients(mixed $listener, \Io\Poll\Context $context, array &$clients, int $maxClients, int $sendBuffer): void
{
    while (true) {
        $stream = @stream_socket_accept($listener, 0);
        if ($stream === false) {
            return;
        }
        if (count($clients) >= $maxClients) {
            fclose($stream);
            continue;
        }
        stream_set_blocking($stream, false);
        $socket = socket_import_stream($stream);
        if ($socket instanceof Socket) {
            socket_set_option($socket, SOL_TCP, TCP_NODELAY, 1);
            if ($sendBuffer > 0) {
                socket_set_option($socket, SOL_SOCKET, SO_SNDBUF, $sendBuffer);
            }
        }
        $client = new NativePollClient($stream);
        $client->watcher = $context->add(new StreamPollHandle($stream), [PollEvent::Read], $client);
        $clients[(int) $stream] = $client;
    }
}

/** @param array<int,NativePollClient> $clients */
function closeNativePollClient(array &$clients, NativePollClient $client): void
{
    $id = (int) $client->stream;
    if (!isset($clients[$id])) {
        return;
    }
    $client->watcher?->remove();
    fclose($client->stream);
    unset($clients[$id]);
}

function updateNativePollWatcher(NativePollClient $client): void
{
    $events = [];
    if (!$client->readClosed && !$client->closeAfterWrite && $client->output === '') {
        $events[] = PollEvent::Read;
    }
    if ($client->output !== '') {
        $events[] = PollEvent::Write;
    }
    if ($events === []) {
        $events[] = PollEvent::Read;
    }
    $client->watcher?->modifyEvents($events);
}

function readNativePollClient(NativePollClient $client): void
{
    while (true) {
        $chunk = @fread($client->stream, 8192);
        if ($chunk === false) {
            $client->readClosed = true;
            return;
        }
        if ($chunk === '') {
            break;
        }
        $client->input .= $chunk;
        $client->lastActivity = microtime(true);
        if (strlen($client->input) > 1024 * 1024) {
            $client->closeAfterWrite = true;
            $client->input = '';
            return;
        }
    }
    if (feof($client->stream)) {
        $client->readClosed = true;
    }
}

function processNativePollRequests(NativePollClient $client, App $app, NativePollIoStats $ioStats): void
{
    while (!$client->closeAfterWrite) {
        if ($client->output !== '') {
            return;
        }
        $parsed = parseNativePollHttpRequest($client->input);
        if ($parsed === null) {
            return;
        }
        if (isset($parsed['error'])) {
            $response = new Response((int) $parsed['error'], ['content-type' => 'text/plain'], 'bad request');
            queueNativePollResponse($client, $response, true);
            flushNativePollClient($client, $ioStats);
            $client->input = '';
            return;
        }

        $client->input = (string) substr($client->input, $parsed['consumed']);
        $client->requests++;
        $client->lastActivity = microtime(true);

        if ($parsed['method'] === 'GET' && $parsed['target'] === '/__prototype/stats') {
            $response = new Response(200, ['content-type' => 'application/json'], json_encode([
                'writeCalls' => $ioStats->writeCalls,
                'blockedWrites' => $ioStats->blockedWrites,
                'partialWrites' => $ioStats->partialWrites,
                'writtenBytes' => $ioStats->writtenBytes,
                'php' => PHP_VERSION,
                'kaly' => \Composer\InstalledVersions::isInstalled('lekoala/kaly') ? \Composer\InstalledVersions::getPrettyVersion('lekoala/kaly') : null,
                'opcacheCli' => extension_loaded('Zend OPcache') && ini_get('opcache.enable_cli') === '1',
                'opcacheJit' => ini_get('opcache.jit'),
                'zendAssertions' => ini_get('zend.assertions'),
            ], JSON_UNESCAPED_SLASHES));
        } else {
            try {
                $response = $app->handle(createNativePollPsrRequest($parsed));
            } catch (Throwable $failure) {
                $response = new Response(
                    500,
                    ['content-type' => 'application/json'],
                    json_encode(['error' => $failure->getMessage()], JSON_UNESCAPED_SLASHES),
                );
            }
        }

        $close = nativePollShouldClose($parsed);
        queueNativePollResponse($client, $response, $close);
        flushNativePollClient($client, $ioStats);
        if ($close) {
            return;
        }
    }
}

/** @return array<string,mixed>|null */
function parseNativePollHttpRequest(string $input): ?array
{
    $headerEnd = strpos($input, "\r\n\r\n");
    if ($headerEnd === false) {
        return strlen($input) > 16384 ? ['error' => 431] : null;
    }
    $head = substr($input, 0, $headerEnd);
    $lines = explode("\r\n", $head);
    $requestLine = array_shift($lines);
    if (!is_string($requestLine) || !preg_match('#^([A-Z]+) ([^ ]+) HTTP/(1\.[01])$#', $requestLine, $match)) {
        return ['error' => 400];
    }

    $headers = [];
    $contentLength = 0;
    $chunked = false;
    foreach ($lines as $line) {
        if (!str_contains($line, ':')) {
            return ['error' => 400];
        }
        [$name, $value] = explode(':', $line, 2);
        $name = trim($name);
        $value = trim($value);
        if ($name === '' || preg_match('/[\x00-\x20\x7f]+/', $name)) {
            return ['error' => 400];
        }
        $headers[$name][] = $value;
        $lower = strtolower($name);
        if ($lower === 'content-length') {
            if (!ctype_digit($value) || (int) $value > 1024 * 1024) {
                return ['error' => 413];
            }
            $contentLength = (int) $value;
        }
        if ($lower === 'transfer-encoding' && strtolower($value) !== 'identity') {
            $chunked = true;
        }
    }
    if ($chunked) {
        return ['error' => 501];
    }

    $consumed = $headerEnd + 4 + $contentLength;
    if (strlen($input) < $consumed) {
        return null;
    }

    return [
        'method' => $match[1],
        'target' => $match[2],
        'version' => $match[3],
        'headers' => $headers,
        'body' => substr($input, $headerEnd + 4, $contentLength),
        'consumed' => $consumed,
    ];
}

/** @param array<string,mixed> $parsed */
function createNativePollPsrRequest(array $parsed): ServerRequest
{
    $query = [];
    parse_str((string) parse_url($parsed['target'], PHP_URL_QUERY), $query);
    $cookies = [];
    foreach ($parsed['headers'] as $name => $values) {
        if (strtolower((string) $name) !== 'cookie') {
            continue;
        }
        foreach ($values as $header) {
            foreach (explode(';', $header) as $part) {
                $pair = explode('=', trim($part), 2);
                if (count($pair) === 2 && $pair[0] !== '') {
                    $cookies[$pair[0]] = urldecode($pair[1]);
                }
            }
        }
    }

    $request = new ServerRequest(
        $parsed['method'],
        $parsed['target'],
        $parsed['headers'],
        $parsed['body'],
        $parsed['version'],
        [
            'REQUEST_METHOD' => $parsed['method'],
            'REQUEST_URI' => $parsed['target'],
            'SERVER_PROTOCOL' => 'HTTP/' . $parsed['version'],
            'REMOTE_ADDR' => '127.0.0.1',
        ],
    );
    return $request->withQueryParams($query)->withCookieParams($cookies);
}

/** @param array<string,mixed> $parsed */
function nativePollShouldClose(array $parsed): bool
{
    $connection = '';
    foreach ($parsed['headers'] as $name => $values) {
        if (strtolower((string) $name) === 'connection') {
            $connection = strtolower(implode(',', $values));
        }
    }
    if (str_contains($connection, 'close')) {
        return true;
    }
    return $parsed['version'] === '1.0' && !str_contains($connection, 'keep-alive');
}

function queueNativePollResponse(NativePollClient $client, ResponseInterface $response, bool $close): void
{
    $body = (string) $response->getBody();
    $headers = [];
    foreach ($response->getHeaders() as $name => $values) {
        if (!in_array(strtolower((string) $name), ['content-length', 'connection'], true)) {
            $headers[$name] = $values;
        }
    }
    $headers['Content-Length'] = [(string) strlen($body)];
    $headers['Connection'] = [$close ? 'close' : 'keep-alive'];

    $head = 'HTTP/' . $response->getProtocolVersion() . ' ' . $response->getStatusCode() . ' ' . $response->getReasonPhrase() . "\r\n";
    foreach ($headers as $name => $values) {
        foreach ($values as $value) {
            $head .= $name . ': ' . $value . "\r\n";
        }
    }
    $client->output .= $head . "\r\n" . $body;
    if ($close) {
        $client->closeAfterWrite = true;
    }
}

function flushNativePollClient(NativePollClient $client, NativePollIoStats $ioStats): void
{
    while ($client->output !== '') {
        $pending = strlen($client->output);
        $written = @fwrite($client->stream, $client->output);
        $ioStats->writeCalls++;
        if ($written === false) {
            $client->closeAfterWrite = true;
            $client->output = '';
            return;
        }
        if ($written === 0) {
            $ioStats->blockedWrites++;
            return;
        }
        if ($written < $pending) {
            $ioStats->partialWrites++;
        }
        $ioStats->writtenBytes += $written;
        $client->output = (string) substr($client->output, $written);
        $client->lastActivity = microtime(true);
    }
}
