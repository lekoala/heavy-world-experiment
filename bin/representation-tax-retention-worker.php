<?php

declare(strict_types=1);

use HeavyWorld\RepresentationTax\RepresentationCanonical;
use HeavyWorld\RepresentationTax\RepresentationDoctrine;
use HeavyWorld\RepresentationTax\RepresentationReader;
use HeavyWorld\RepresentationTax\TransferMetrics;

require dirname(__DIR__) . '/vendor/autoload.php';

if ($argc !== 7) {
    fwrite(STDERR, "usage: representation-tax-retention-worker.php <schema> <variant> <shape> <view> <reads> <reset|retained>\n");
    exit(2);
}
[, $schema, $variant, $shape, $view, $reads, $mode] = array_values($argv);
$reads = max(1, (int) $reads);
$reset = $mode === 'reset';
if (!$reset && $mode !== 'retained') {
    fwrite(STDERR, "mode must be reset or retained\n");
    exit(2);
}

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
$pdo = null;
$metrics = new TransferMetrics();
if ($doctrine) {
    [$em] = RepresentationDoctrine::connect($schema);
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
        'rssBytes' => $rss,
    ];
};

$warm = $read();
unset($warm);
if ($em !== null) {
    $em->clear();
}
gc_collect_cycles();

$series = [];
for ($index = 1; $index <= $reads; $index++) {
    $before = $snapshot();
    $result = $read();
    $afterRead = $snapshot();
    $identityMapEntries = $em !== null ? RepresentationDoctrine::identityMapSize($em) : 0;
    $digest = RepresentationCanonical::digest($result);
    unset($result);
    gc_collect_cycles();
    $afterRelease = $snapshot();
    if ($reset && $em !== null) {
        $em->clear();
    }
    gc_collect_cycles();
    $afterReset = $snapshot();
    $series[] = [
        'read' => $index,
        'canonicalDigest' => $digest,
        'identityMapEntries' => $identityMapEntries,
        'before' => $before,
        'afterRead' => $afterRead,
        'afterRelease' => $afterRelease,
        'afterReset' => $afterReset,
    ];
}

echo json_encode(['mode' => $mode, 'series' => $series], JSON_THROW_ON_ERROR);
