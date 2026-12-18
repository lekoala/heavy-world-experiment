<?php

declare(strict_types=1);

use HeavyWorld\RuntimeShift\RuntimeConfig;
use HeavyWorld\RuntimeShift\RuntimeHttpKernel;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$kernel = new RuntimeHttpKernel(RuntimeConfig::fromEnvironment());

$handler = static function () use ($kernel): void {
    try {
        $result = $kernel->handleQuery($_GET);
        http_response_code($result['status']);
        header('Content-Type: application/json');
        echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
    } catch (Throwable $failure) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['error' => $failure->getMessage(), 'exceptionClass' => $failure::class], JSON_UNESCAPED_SLASHES);
    }
};

$maxRequests = (int) ($_SERVER['MAX_REQUESTS'] ?? 0);
for ($nbRequests = 0; !$maxRequests || $nbRequests < $maxRequests; ++$nbRequests) {
    $keepRunning = frankenphp_handle_request($handler);
    gc_collect_cycles();
    if (!$keepRunning || !$kernel->workerReuseAllowed()) {
        break;
    }
}
