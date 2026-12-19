<?php

declare(strict_types=1);

/**
 * Isolated one-way latency proxy for the infrastructure-sensitivity experiment.
 *
 * php benchmarks/infra/latency-proxy.php <listen-port> <target-port> <delay-ms> <stats-file>
 *
 * Model: latency applies per network flight, not per TCP segment. The loop is
 * driven by stream_select with microsecond resolution, so incoming data is
 * read as soon as it arrives — never blocked behind a sleep. Every chunk is
 * timestamped on arrival and forwarded once arrival + one-way delay has
 * passed; chunks of one response burst therefore pipeline behind the first
 * one, as they would on a real network.
 *
 * Chunk counting is approximate protocol evidence only: TCP segmentation does
 * not map exactly to PostgreSQL messages. Cumulative counts are appended to
 * the stats file as JSON lines when a client connection closes.
 */

if ($argc < 5) {
    fwrite(STDERR, "usage: latency-proxy.php <listen> <target> <delay-ms> <stats-file>\n");
    exit(2);
}
[$script, $listenPort, $targetPort, $delayMs, $statsFile] = $argc === 5 ? $argv : exit(2);
$delay = ((float) $delayMs) / 1000.0;

$server = stream_socket_server('tcp://127.0.0.1:' . (int) $listenPort, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, 'listen failed: ' . $errstr . PHP_EOL);
    exit(1);
}
stream_set_blocking($server, false);

$counts = ['clientToServer' => 0, 'serverToClient' => 0, 'connections' => 0];
/** @var array<int,array{in:resource,out:resource,queue:list<array{float,string}>,key:string,peer:int}> */
$pipes = [];
$nextId = 1;

while (true) {
    $read = [$server];
    $write = [];
    $except = null;
    $now = microtime(true);
    $nextDue = null;
    foreach ($pipes as $id => $pipe) {
        if (!feof($pipe['in'])) {
            $read[$id] = $pipe['in'];
        }
        if ($pipe['queue'] !== []) {
            $due = $pipe['queue'][0]['t'] + $delay;
            $nextDue = $nextDue === null ? $due : min($nextDue, $due);
            // Watch writability whenever data is due or a partial write is
            // pending: non-blocking fwrite() may accept only part of a chunk.
            if ($pipe['queue'][0]['off'] > 0 || $due <= microtime(true)) {
                $write['w' . $id] = $pipe['out'];
            }
        }
    }
    $timeoutUs = 100000;
    if ($nextDue !== null) {
        $timeoutUs = max(0, (int) (($nextDue - microtime(true)) * 1_000_000));
    }
    $sec = intdiv($timeoutUs, 1_000_000);
    $usec = $timeoutUs % 1_000_000;
    $ready = @stream_select($read, $write, $except, $sec, $usec);
    if ($ready === false) {
        continue;
    }

    foreach ($read as $key => $socket) {
        if ($socket === $server) {
            $client = @stream_socket_accept($server, 0);
            if ($client === false) {
                continue;
            }
            stream_set_blocking($client, false);
            $upstream = @stream_socket_client('tcp://127.0.0.1:' . (int) $targetPort, $errno, $errstr, 2);
            if ($upstream === false) {
                fclose($client);
                continue;
            }
            stream_set_blocking($upstream, false);
            $counts['connections']++;
            $a = $nextId++;
            $b = $nextId++;
            $pipes[$a] = ['in' => $client, 'out' => $upstream, 'queue' => [], 'key' => 'clientToServer', 'peer' => $b];
            $pipes[$b] = ['in' => $upstream, 'out' => $client, 'queue' => [], 'key' => 'serverToClient', 'peer' => $a];
            continue;
        }
        $id = (int) $key;
        // Closing one direction closes the mirrored socket pair. The other
        // direction may still be present in the current $read snapshot, so it
        // must be skipped instead of fread()ing an already-closed resource.
        if (!isset($pipes[$id])) {
            continue;
        }
        $data = @fread($socket, 65536);
        if ($data === '' || $data === false) {
            if (feof($socket)) {
                closePipe($id);
            }
            continue;
        }
        $pipes[$id]['queue'][] = ['t' => microtime(true), 'data' => $data, 'off' => 0];
        $counts[$pipes[$id]['key']]++;
    }

    // Forward due chunks in timestamp order, handling partial writes: the
    // unwritten remainder stays at the head of the queue until the socket
    // accepts it.
    $now = microtime(true);
    foreach ($pipes as $id => $pipe) {
        while (isset($pipes[$id]) && $pipes[$id]['queue'] !== [] && $pipes[$id]['queue'][0]['t'] + $delay <= $now) {
            $head = $pipes[$id]['queue'][0];
            $written = @fwrite($pipes[$id]['out'], substr($head['data'], $head['off']));
            if ($written === false) {
                closePipe($id);
                break;
            }
            if ($written === 0) {
                break;
            }
            $pipes[$id]['queue'][0]['off'] += $written;
            if ($pipes[$id]['queue'][0]['off'] >= strlen($head['data'])) {
                array_shift($pipes[$id]['queue']);
            } else {
                break;
            }
        }
    }
}

function closePipe(int $id): void
{
    global $pipes, $counts, $statsFile;
    if (!isset($pipes[$id])) {
        return;
    }
    $pipe = $pipes[$id];
    $peer = $pipe['peer'];
    // Both directions share the same two socket resources (in/out mirrored);
    // close each resource exactly once and drop the whole pair.
    $resources = [];
    foreach ([$id, $peer] as $pid) {
        if (isset($pipes[$pid])) {
            foreach (['in', 'out'] as $side) {
                $resources[(int) $pipes[$pid][$side]] = $pipes[$pid][$side];
            }
        }
    }
    unset($pipes[$id], $pipes[$peer]);
    foreach ($resources as $resource) {
        fclose($resource);
    }
    // Snapshot on every connection close regardless of which direction
    // detects EOF first; entries are cumulative and ordered by close time.
    file_put_contents($statsFile, json_encode($counts) . "\n", FILE_APPEND);
}
