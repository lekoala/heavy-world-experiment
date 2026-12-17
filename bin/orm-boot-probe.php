<?php

declare(strict_types=1);

/**
 * Child probe for C4.2: boots one EntityManager in a fresh PHP process — the
 * PHP-FPM per-request model — forces metadata construction for the entity
 * graph and prints the timing as JSON. The parent orchestrates cache modes:
 *   none            — metadata cache explicitly disabled
 *   filesystem      — Symfony FilesystemAdapter at the given directory
 *
 * Usage: php bin/orm-boot-probe.php <none|filesystem> [cache-dir]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

$mode = $argv[1] ?? 'none';
$cacheDir = $argv[2] ?? null;

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$parts = [];
foreach (explode(';', (string) preg_replace('/^pgsql:/', '', $dsn)) as $part) {
    [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
    $parts[$key] = $value;
}
$connection = DriverManager::getConnection([
    'driver' => 'pdo_pgsql',
    'host' => $parts['host'] ?? '127.0.0.1',
    'port' => (int) ($parts['port'] ?? 55432),
    'dbname' => $parts['dbname'] ?? 'heavy_world_test',
    'user' => getenv('HEAVY_WORLD_USER') ?: 'heavy',
    'password' => getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
]);
// A plain Configuration has no caches at all — every cache is an explicit
// opt-in per variant, unlike ORMSetup dev mode which silently installs
// in-process ArrayAdapters for metadata and query caches.
$config = new Configuration();
$config->setMetadataDriverImpl(new AttributeDriver([$root . '/src/DoctrineUow/Entity']));
$config->enableNativeLazyObjects(true);
if ($mode === 'filesystem') {
    $config->setMetadataCache(new FilesystemAdapter('orm-meta', 0, $cacheDir));
} elseif ($mode !== 'none') {
    throw new LogicException('unknown mode ' . $mode);
}

$start = hrtime(true);
$em = new EntityManager($connection, $config);
$ns = 'HeavyWorld\\DoctrineUow\\Entity';
foreach (['Product', 'Order', 'OrderLine', 'Customer', 'StockLevel', 'Category', 'Warehouse', 'Payment', 'StockMovement'] as $entity) {
    $em->getClassMetadata($ns . '\\' . $entity);
}
$elapsedMs = (hrtime(true) - $start) / 1e6;
echo json_encode(['mode' => $mode, 'bootMs' => round($elapsedMs, 3)], JSON_THROW_ON_ERROR) . "\n";
