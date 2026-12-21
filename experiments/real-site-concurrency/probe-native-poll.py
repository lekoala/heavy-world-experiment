#!/usr/bin/env python3
import argparse
import concurrent.futures
import json
import socket
import time

parser = argparse.ArgumentParser()
parser.add_argument('--port', type=int, required=True)
parser.add_argument('--out', required=True)
args = parser.parse_args()
port = args.port


def request_bytes(path, connection='keep-alive'):
    return (
        f'GET {path} HTTP/1.1\r\n'
        'Host: 127.0.0.1\r\n'
        f'Connection: {connection}\r\n'
        '\r\n'
    ).encode('ascii')


def read_response(reader):
    status_line = reader.readline().decode('iso-8859-1').rstrip('\r\n')
    if not status_line:
        raise RuntimeError('eof before response head')
    status = int(status_line.split(' ', 2)[1])
    headers = {}
    while True:
        line = reader.readline().decode('iso-8859-1').rstrip('\r\n')
        if line == '':
            break
        name, value = line.split(':', 1)
        headers[name.strip().lower()] = value.strip()
    length = int(headers['content-length'])
    body = reader.read(length)
    if len(body) != length:
        raise RuntimeError(f'short body: {len(body)} != {length}')
    return {'status': status, 'headers': headers, 'body': body}


def fetch(path, connection='close'):
    started = time.perf_counter()
    with socket.create_connection(('127.0.0.1', port), timeout=3) as sock:
        sock.sendall(request_bytes(path, connection))
        with sock.makefile('rb') as reader:
            response = read_response(reader)
    response['elapsedMs'] = (time.perf_counter() - started) * 1000
    return response


def json_body(response):
    if response['status'] != 200:
        raise RuntimeError(f'unexpected status {response["status"]}: {response["body"][:200]!r}')
    return json.loads(response['body'])

checks = []

def check(name, fn):
    started = time.perf_counter()
    detail = fn()
    checks.append({
        'name': name,
        'ok': True,
        'elapsedMs': round((time.perf_counter() - started) * 1000, 3),
        'detail': detail,
    })

def static_check():
    payload = json_body(fetch('/static?seq=101'))
    assert payload == {'workload': 'static', 'sequence': 101}, payload
    return payload

def read_check():
    payload = json_body(fetch('/read?seq=102&id=42'))
    row = payload['row']
    assert payload['workload'] == 'read' and payload['sequence'] == 102, payload
    assert row['id'] == 42 and row['sku'] == 'real-site-product-42', row
    return {'id': row['id'], 'sku': row['sku']}

def fragmented_check():
    req = request_bytes('/static?seq=103')
    cut = len(req) // 2
    with socket.create_connection(('127.0.0.1', port), timeout=3) as sock:
        sock.settimeout(0.2)
        sock.sendall(req[:cut])
        premature = False
        try:
            premature = bool(sock.recv(1))
        except TimeoutError:
            premature = False
        assert not premature, 'server responded before the request head was complete'
        sock.settimeout(3)
        sock.sendall(req[cut:])
        with sock.makefile('rb') as reader:
            payload = json_body(read_response(reader))
    assert payload['sequence'] == 103, payload
    return {'splitAt': cut, 'prematureResponse': premature}

def keepalive_check():
    with socket.create_connection(('127.0.0.1', port), timeout=3) as sock:
        with sock.makefile('rb') as reader:
            sock.sendall(request_bytes('/static?seq=104'))
            first = json_body(read_response(reader))
            sock.sendall(request_bytes('/static?seq=105'))
            second = json_body(read_response(reader))
    assert [first['sequence'], second['sequence']] == [104, 105], (first, second)
    return {'requestsOnConnection': 2}

def pipelined_check():
    with socket.create_connection(('127.0.0.1', port), timeout=3) as sock:
        with sock.makefile('rb') as reader:
            sock.sendall(request_bytes('/static?seq=106') + request_bytes('/static?seq=107'))
            first = json_body(read_response(reader))
            second = json_body(read_response(reader))
    assert [first['sequence'], second['sequence']] == [106, 107], (first, second)
    return {'pipelinedResponses': 2}

def concurrent_check():
    def one(index):
        payload = json_body(fetch(f'/static?seq={200 + index}'))
        return payload['sequence']
    with concurrent.futures.ThreadPoolExecutor(max_workers=16) as executor:
        sequences = list(executor.map(one, range(64)))
    assert sorted(sequences) == list(range(200, 264)), sequences
    return {'clients': 16, 'requests': len(sequences)}

def concurrent_pdo_check():
    def one(index):
        payload = json_body(fetch(f'/read?seq={500 + index}&id={1 + (index % 100)}'))
        return payload['sequence'], payload['row']['id']
    started = time.perf_counter()
    with concurrent.futures.ThreadPoolExecutor(max_workers=8) as executor:
        results = list(executor.map(one, range(32)))
    elapsed = time.perf_counter() - started
    assert sorted(row[0] for row in results) == list(range(500, 532)), results
    return {'clients': 8, 'requests': len(results), 'wallMs': round(elapsed * 1000, 3), 'execution': 'correct under serialized blocking PDO'}

def pipelined_burst_check():
    count = 1000
    before = json_body(fetch('/__prototype/stats'))
    started = time.perf_counter()
    with socket.create_connection(('127.0.0.1', port), timeout=5) as sock:
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 4096)
        payload = b''.join(request_bytes(f'/static?seq={600 + index}') for index in range(count))
        sock.sendall(payload)
        time.sleep(0.1)
        sequences = []
        with sock.makefile('rb') as reader:
            for _ in range(count):
                payload = json_body(read_response(reader))
                sequences.append(payload['sequence'])
    elapsed = time.perf_counter() - started
    after = json_body(fetch('/__prototype/stats'))
    assert sequences == list(range(600, 600 + count)), sequences[:5]
    write_delta = {key: after[key] - before[key] for key in ['writeCalls', 'blockedWrites', 'partialWrites', 'writtenBytes']}
    assert write_delta['writtenBytes'] > 0, write_delta
    return {'pipelinedRequests': count, 'wallMs': round(elapsed * 1000, 3), 'receiveBuffer': 4096, 'serverSendBuffer': 4096, 'ordering': 'exact', 'writeDelta': write_delta}

def content_length_check():
    response = fetch('/report?seq=300')
    payload = json_body(response)
    assert len(response['body']) == int(response['headers']['content-length'])
    assert payload['workload'] == 'report' and payload['sequence'] == 300
    return {'bytes': len(response['body']), 'rows': len(payload['rows'])}

def sequential_smoke():
    started = time.perf_counter()
    with socket.create_connection(('127.0.0.1', port), timeout=3) as sock:
        with sock.makefile('rb') as reader:
            for index in range(100):
                sock.sendall(request_bytes(f'/static?seq={400 + index}'))
                payload = json_body(read_response(reader))
                assert payload['sequence'] == 400 + index
    elapsed = time.perf_counter() - started
    return {'requests': 100, 'wallMs': round(elapsed * 1000, 3), 'requestsPerSecond': round(100 / elapsed, 1)}

runtime_details = json_body(fetch('/__prototype/stats'))

for name, fn in [
    ('static-json', static_check),
    ('pdo-read', read_check),
    ('fragmented-request', fragmented_check),
    ('keep-alive-two-requests', keepalive_check),
    ('pipelined-two-requests', pipelined_check),
    ('concurrent-static-clients', concurrent_check),
    ('concurrent-pdo-reads', concurrent_pdo_check),
    ('pipelined-burst-backpressure', pipelined_burst_check),
    ('report-content-length', content_length_check),
    ('sequential-keepalive-smoke', sequential_smoke),
]:
    check(name, fn)

source = 'experiments/real-site-concurrency/servers/native-poll-kaly.php'
try:
    lines = open(source).read().splitlines()
except FileNotFoundError:
    lines = open('/app/experiments/real-site-concurrency/servers/native-poll-kaly.php').read().splitlines()
non_empty = [line for line in lines if line.strip()]
artifact = {
    'meta': {
        'kind': 'native-poll-prototype-smoke',
        'server': source,
        'serverLines': len(lines),
        'serverNonEmptyLines': len(non_empty),
        'php': runtime_details['php'],
        'kaly': runtime_details['kaly'],
        'opcacheCli': runtime_details['opcacheCli'],
        'opcacheJit': runtime_details['opcacheJit'],
        'zendAssertions': runtime_details['zendAssertions'],
        'date': time.strftime('%Y-%m-%d %H:%M:%S %Z'),
        'scope': 'prototype correctness smoke, not a production readiness or performance benchmark',
    },
    'checks': checks,
}
with open(args.out, 'w') as fh:
    json.dump(artifact, fh, indent=2)
print(json.dumps(artifact, indent=2))
