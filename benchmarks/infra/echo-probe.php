<?php

declare(strict_types=1);

/**
 * Echo-server validation probe for the latency proxy (P4.1 mechanism evidence).
 *
 * php benchmarks/infra/echo-probe.php server <port>   — raw TCP echo server
 * php benchmarks/infra/echo-probe.php client <port>   — prints JSON median/p90
 *                                                       round-trip durations of
 *                                                       single-byte echo exchanges
 *
 * A correct proxy adds exactly 2 × nominal one-way delay to a single
 * request/response exchange. This probe is the mechanism validation evidence;
 * it does not involve PostgreSQL at all.
 */

$mode = $argv[1] ?? null;
$port = (int) ($argv[2] ?? 0);
if ($mode === null || $port <= 0) {
    fwrite(STDERR, "usage: echo-probe.php server|client <port>\n");
    exit(2);
}

if ($mode === 'server') {
    $srv = stream_socket_server('tcp://127.0.0.1:' . $port);
    if ($srv === false) {
        exit(1);
    }
    while ($c = stream_socket_accept($srv, -1)) {
        stream_set_timeout($c, 5);
        while (($d = fread($c, 1024)) !== '' && $d !== false) {
            fwrite($c, $d);
        }
        fclose($c);
    }
    exit(0);
}

// client: one persistent connection, repeated single-byte echo round trips.
$times = [];
$c = stream_socket_client('tcp://127.0.0.1:' . $port);
if ($c === false) {
    fwrite(STDERR, "echo client cannot connect\n");
    exit(1);
}
stream_set_timeout($c, 5);
for ($i = 0; $i < 60; $i++) {
    $t = microtime(true);
    fwrite($c, 'x');
    fread($c, 1);
    $times[] = (microtime(true) - $t) * 1000;
    if ($i === 0) {
        $times = []; // warmup excluded
    }
}
fclose($c);
sort($times);
$n = count($times);
echo json_encode([
    'echoMedianMs' => round($times[(int) (($n - 1) / 2)], 4),
    'echoP90Ms' => round($times[(int) (($n - 1) * 0.9)], 4),
    'samples' => $n,
]) . "\n";
