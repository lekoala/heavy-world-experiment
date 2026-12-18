<?php

declare(strict_types=1);

/**
 * Downloads the exact local runtime binaries used by the runtime-shift matrix.
 * They are large executables and intentionally stay in ignored runtime/bin/.
 */

$root = dirname(__DIR__);
$binDir = $root . '/runtime/bin';
if (!is_dir($binDir) && !mkdir($binDir, 0777, true)) {
    throw new RuntimeException('Cannot create runtime/bin');
}

$download = static function (string $url, string $target, string $sha256): void {
    if (!is_file($target)) {
        $tmp = $target . '.tmp';
        $command = ['curl', '-fL', '--retry', '2', '-o', $tmp, $url];
        $process = proc_open($command, [1 => STDOUT, 2 => STDERR], $pipes);
        $code = proc_close($process);
        if ($code !== 0 || !is_file($tmp)) {
            throw new RuntimeException('Download failed: ' . $url);
        }
        rename($tmp, $target);
        chmod($target, 0755);
    }
    $actual = hash_file('sha256', $target);
    if ($actual !== $sha256) {
        throw new RuntimeException('SHA256 mismatch for ' . $target . ': expected ' . $sha256 . ', got ' . $actual);
    }
};

$franken = $binDir . '/frankenphp-1.9.1-gnu';
$download(
    'https://github.com/php/frankenphp/releases/download/v1.9.1/frankenphp-linux-x86_64-gnu',
    $franken,
    '840a24b57606bc18b7a4d51bb1f4c0b4c135d9938de4c6708502d7bd062db96c',
);

$rrArchive = $binDir . '/roadrunner-3.5.0-linux-amd64.tar.gz';
$download(
    'https://github.com/roadrunner-server/roadrunner/releases/download/v3.5.0/roadrunner-3.5.0-linux-amd64.tar.gz',
    $rrArchive,
    '0a5ca9427c62206b64a27f4c4537fcad2c4a692ca9dac9a6bfe8f549263a3d2a',
);
if (!is_file($binDir . '/rr')) {
    exec('tar -xzf ' . escapeshellarg($rrArchive) . ' -C ' . escapeshellarg($binDir) . ' --strip-components=1 roadrunner-3.5.0-linux-amd64/rr', $output, $code);
    if ($code !== 0) {
        throw new RuntimeException('RoadRunner archive extraction failed');
    }
    chmod($binDir . '/rr', 0755);
}

echo "runtime binaries ready\n";
echo trim((string) shell_exec(escapeshellarg($franken) . ' version 2>/dev/null')), "\n";
echo trim((string) shell_exec(escapeshellarg($binDir . '/rr') . ' --version 2>/dev/null')), "\n";
