<?php

declare(strict_types=1);

require __DIR__ . '/pdo-workloads.php';

try {
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $workload = trim($path, '/') ?: 'static';
    $query = array_map('strval', $_GET);
    $payload = $workload === 'static'
        ? realSiteHandlePdo(null, $workload, $query)
        : realSiteHandlePdo(realSitePdo(true), $workload, $query);
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
} catch (Throwable $failure) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => $failure->getMessage()], JSON_UNESCAPED_SLASHES);
}
