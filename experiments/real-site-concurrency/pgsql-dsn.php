<?php

declare(strict_types=1);

/** @return array<string,string> */
function realSiteParsePgsqlDsn(string $dsn): array
{
    $conninfo = (string) preg_replace('/^pgsql:/i', '', $dsn);
    $parts = [];
    $length = strlen($conninfo);
    $offset = 0;
    while ($offset < $length) {
        while ($offset < $length && (ctype_space($conninfo[$offset]) || $conninfo[$offset] === ';')) {
            $offset++;
        }
        if ($offset >= $length) {
            break;
        }
        $keyStart = $offset;
        while ($offset < $length && !ctype_space($conninfo[$offset]) && !in_array($conninfo[$offset], ['=', ';'], true)) {
            $offset++;
        }
        $key = substr($conninfo, $keyStart, $offset - $keyStart);
        while ($offset < $length && ctype_space($conninfo[$offset])) {
            $offset++;
        }
        if ($key === '' || $offset >= $length || $conninfo[$offset] !== '=') {
            throw new RuntimeException('malformed PostgreSQL DSN near offset ' . $keyStart);
        }
        $offset++;
        while ($offset < $length && ctype_space($conninfo[$offset])) {
            $offset++;
        }
        $value = '';
        if ($offset < $length && $conninfo[$offset] === "'") {
            $offset++;
            while ($offset < $length && $conninfo[$offset] !== "'") {
                if ($conninfo[$offset] === '\\' && $offset + 1 < $length) {
                    $offset++;
                }
                $value .= $conninfo[$offset];
                $offset++;
            }
            if ($offset >= $length) {
                throw new RuntimeException('unterminated quoted PostgreSQL DSN value for ' . $key);
            }
            $offset++;
        } else {
            while ($offset < $length && !ctype_space($conninfo[$offset]) && $conninfo[$offset] !== ';') {
                if ($conninfo[$offset] === '\\' && $offset + 1 < $length) {
                    $offset++;
                }
                $value .= $conninfo[$offset];
                $offset++;
            }
        }
        $parts[$key] = $value;
    }
    return $parts;
}

/** @return array{dsn:string,user:string,password:string,host:string,port:int,dbname:string} */
function realSiteRuntimeDatabaseConfig(): array
{
    $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
    $parts = realSiteParsePgsqlDsn($dsn);
    $supportedKeys = ['host', 'hostaddr', 'port', 'dbname', 'user', 'password'];
    $unsupportedKeys = array_diff(array_keys($parts), $supportedKeys);
    if ($unsupportedKeys !== []) {
        throw new RuntimeException('unsupported HEAVY_WORLD_DSN options for real-site runtime containers: ' . implode(',', $unsupportedKeys));
    }
    $user = getenv('HEAVY_WORLD_USER') ?: ($parts['user'] ?? 'heavy');
    $password = getenv('HEAVY_WORLD_PASSWORD') ?: ($parts['password'] ?? 'heavy');
    $host = (string) (($parts['hostaddr'] ?? '') !== '' ? $parts['hostaddr'] : ($parts['host'] ?? ''));
    if ($host === '' || str_starts_with($host, '/') || str_contains($host, ',')) {
        throw new RuntimeException('real-site runtime containers require one TCP host or hostaddr in HEAVY_WORLD_DSN');
    }
    return [
        'dsn' => $dsn,
        'user' => $user,
        'password' => $password,
        'host' => $host,
        'port' => (int) ($parts['port'] ?? 5432),
        'dbname' => $parts['dbname'] ?? $user,
    ];
}
