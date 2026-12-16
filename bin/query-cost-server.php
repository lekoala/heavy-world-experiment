<?php

declare(strict_types=1);

use HeavyWorld\QueryCost\Q1NPlusOneOrderHistory;
use Kaly\Db\Database;
use Kaly\Db\QueryRecorder;

require dirname(__DIR__) . '/vendor/autoload.php';

// Dedicated query-cost probe server: one inclusive query capture per HTTP
// request, reported back as response headers. This demonstrates request-scoped
// measurement without modifying the cross-process harness.
$schema = getenv('QC_SCHEMA');
$dsn = getenv('QC_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$pdo = new PDO($dsn, getenv('QC_USER') ?: 'heavy', getenv('QC_PASSWORD') ?: 'heavy', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET search_path TO ' . $schema);
$recorder = new QueryRecorder();
$db = new Database($pdo, observer: $recorder->record(...), parameterFingerprints: true);

$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
if ($path !== '/history') {
    http_response_code(404);
    echo json_encode(['error' => 'not found']);
    return true;
}

$customerId = (int) ($_GET['customer'] ?? 0);
$capture = $recorder->open();
$result = null;
$error = null;
try {
    $result = (new Q1NPlusOneOrderHistory($db))->history($customerId);
} catch (Throwable $caughtError) {
    $error = $caughtError->getMessage();
}
$report = $capture->close();

header('X-Query-Count: ' . $report->queryCount());
header('X-Query-Distinct-Shapes: ' . count($report->sqlShapes()));
header('X-Query-Duplicate-Read-Shapes: ' . count($report->duplicateReads()));
header('X-Query-Fingerprinted: ' . $report->fingerprintedQueryCount());
header('Content-Type: application/json');
if ($error !== null) {
    http_response_code(400);
    echo json_encode(['error' => $error]);
} else {
    echo json_encode(['orders' => count($result['orders'] ?? [])]);
}
return true;
