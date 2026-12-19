<?php

declare(strict_types=1);

use HeavyWorld\RepresentationTax\DoctrineTransferMeter;
use HeavyWorld\RepresentationTax\RepresentationCanonical;
use HeavyWorld\RepresentationTax\RepresentationDoctrine;
use HeavyWorld\RepresentationTax\RepresentationReader;
use HeavyWorld\RepresentationTax\TransferMetrics;

require dirname(__DIR__) . '/vendor/autoload.php';

if ($argc !== 5) {
    fwrite(STDERR, "usage: representation-tax-worker.php <schema> <variant> <shape> <view>\n");
    exit(2);
}
[, $schema, $variant, $shape, $view] = $argv;

$doctrine = in_array($variant, [
    'r1-doctrine-lazy',
    'r2-doctrine-fetch-join',
    'r3-doctrine-grouped',
    'r4-doctrine-projection',
], true);

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';

$em = null;
$meter = null;
$pdo = null;
$metrics = new TransferMetrics();
if ($doctrine) {
    [$em, $meter] = RepresentationDoctrine::connect($schema);
    $metrics = $meter->metrics;
} else {
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('SET search_path TO ' . $schema);
}

$read = static function () use ($doctrine, $em, $pdo, $metrics, $variant, $shape, $view): array {
    if ($doctrine) {
        return RepresentationReader::readDoctrine($em, $metrics, $variant, $shape, $view);
    }
    return RepresentationReader::readDirect($pdo, $metrics, $variant, $shape, $view);
};

// Warm metadata, driver caches and database buffers, then make the measured
// operation start from a clean application state.
$warm = $read();
unset($warm);
if ($em !== null) {
    $em->clear();
}
gc_collect_cycles();
$metrics->statementCount = 0;
$metrics->rowCount = 0;
$metrics->columnValueCount = 0;
$metrics->bytesProxy = 0;
$metrics->driverMs = 0.0;
$metrics->materializedObjectCount = 0;
$metrics->jsonDocumentCount = 0;
if (function_exists('memory_reset_peak_usage')) {
    memory_reset_peak_usage();
}

$snapshot = static function (): array {
    $rss = 0;
    $statm = @file_get_contents('/proc/self/statm');
    if (is_string($statm)) {
        $parts = explode(' ', trim($statm));
        $rss = ((int) ($parts[1] ?? 0)) * 4096;
    }
    return [
        'usedBytes' => memory_get_usage(false),
        'allocatedBytes' => memory_get_usage(true),
        'peakBytes' => memory_get_peak_usage(false),
        'rssBytes' => $rss,
    ];
};
$cpuMicros = static function (): int {
    $usage = getrusage();
    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
        + intdiv($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'], 1);
};

$memoryBefore = $snapshot();
$cpuBefore = $cpuMicros();
$started = microtime(true);
$result = $read();
$wallMs = (microtime(true) - $started) * 1000;
$cpuMicrosUsed = $cpuMicros() - $cpuBefore;
$memoryAfterRead = $snapshot();
$identityMapEntries = $em !== null ? RepresentationDoctrine::identityMapSize($em) : 0;
if (in_array($variant, ['r1-doctrine-lazy', 'r2-doctrine-fetch-join', 'r3-doctrine-grouped'], true)) {
    $metrics->materializedObjectCount += $identityMapEntries;
}
$canonicalFacts = [
    'orderCount' => 0,
    'lineCountTotal' => 0,
    'quantityTotal' => 0,
    'paymentAttemptCountTotal' => 0,
    'confirmedPaymentMinor' => 0,
    'detailLineCount' => 0,
    'detailPaymentCount' => 0,
];
foreach ($result['orders'] as $order) {
    $canonicalFacts['orderCount']++;
    $canonicalFacts['lineCountTotal'] += (int) $order['lineCount'];
    $canonicalFacts['quantityTotal'] += (int) $order['quantityTotal'];
    $canonicalFacts['paymentAttemptCountTotal'] += (int) $order['paymentAttemptCount'];
    $canonicalFacts['confirmedPaymentMinor'] += (int) $order['confirmedPaymentMinor'];
    $canonicalFacts['detailLineCount'] += isset($order['lines']) && is_array($order['lines']) ? count($order['lines']) : 0;
    $canonicalFacts['detailPaymentCount'] += isset($order['payments']) && is_array($order['payments']) ? count($order['payments']) : 0;
}
$digest = RepresentationCanonical::digest($result);
$canonicalFactsJson = json_encode($canonicalFacts, JSON_THROW_ON_ERROR);
unset($result, $canonicalFacts);
gc_collect_cycles();
$memoryAfterRelease = $snapshot();
if ($em !== null) {
    $em->clear();
}
gc_collect_cycles();
$memoryAfterReset = $snapshot();

echo json_encode([
    'canonicalDigest' => $digest,
    'canonicalFacts' => json_decode($canonicalFactsJson, true, 512, JSON_THROW_ON_ERROR),
    'wallMs' => round($wallMs, 3),
    'cpuMs' => round($cpuMicrosUsed / 1000, 3),
    'transfer' => $metrics->export(),
    'identityMapEntries' => $identityMapEntries,
    'memory' => [
        'before' => $memoryBefore,
        'afterRead' => $memoryAfterRead,
        'afterRelease' => $memoryAfterRelease,
        'afterReset' => $memoryAfterReset,
    ],
], JSON_THROW_ON_ERROR);
