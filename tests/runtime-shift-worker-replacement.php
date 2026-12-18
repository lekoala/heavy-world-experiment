<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$spawn = static function () use ($root): array {
    $process = proc_open(
        [PHP_BINARY, '-d', 'zend.assertions=1', $root . '/experiments/runtime-shift/application/cli-worker.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        ['RUNTIME_SHIFT_STRATEGY' => 's3'],
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot spawn runtime-shift CLI worker');
    }
    return [$process, $pipes];
};

$roundTrip = static function (array $pipes, array $query): array {
    fwrite($pipes[0], json_encode($query, JSON_THROW_ON_ERROR) . "\n");
    fflush($pipes[0]);
    $line = fgets($pipes[1]);
    if (!is_string($line)) {
        throw new RuntimeException('Worker closed stdout');
    }
    $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded) || !is_array($decoded['body'] ?? null)) {
        throw new RuntimeException('Invalid worker response');
    }
    return $decoded;
};

$close = static function (array $pipes, mixed $process): void {
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
};

[$process, $pipes] = $spawn();
try {
    $healthy = $roundTrip($pipes, ['workload' => 'w0', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'replacement-before']);
    $failedReset = $roundTrip($pipes, ['workload' => 'w0', 'user' => 'user-a', 'org' => 'org-a', 'resetFailure' => '1', 'requestId' => 'replacement-reset-failure']);
    $afterFailure = $roundTrip($pipes, ['workload' => 'w0', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'replacement-after-failure']);
} finally {
    $close($pipes, $process);
}

$assert($healthy['status'] === 200, 'initial worker request was not healthy');
$assert($failedReset['status'] === 503 && ($failedReset['body']['workerReuseAllowed'] ?? true) === false, 'failed reset did not forbid worker reuse');
$assert($afterFailure['status'] === 503 && str_contains((string) ($afterFailure['body']['error'] ?? ''), 'unsafe'), 'unsafe worker continued serving presumed-safe requests');

[$replacementProcess, $replacementPipes] = $spawn();
try {
    $replacement = $roundTrip($replacementPipes, ['workload' => 'w0', 'user' => 'user-a', 'org' => 'org-a', 'requestId' => 'replacement-after-restart']);
} finally {
    $close($replacementPipes, $replacementProcess);
}
$assert($replacement['status'] === 200, 'replacement worker did not recover');
$assert(($replacement['body']['worker']['bootId'] ?? null) !== ($healthy['body']['worker']['bootId'] ?? null), 'replacement worker boot identity did not change');

echo "runtime-shift worker replacement assertions passed\n";
