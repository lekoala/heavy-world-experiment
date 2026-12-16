<?php

declare(strict_types=1);

/**
 * Query compilation lifecycle (C4.2): ORM metadata construction and DQL-to-SQL
 * compilation costs, repeated versus cached versus reused. This measures ORM
 * query compilation only — never PostgreSQL execution planning and never
 * cached query results.
 *
 * Variants:
 *   c1noCacheNewQuery  — no query cache, fresh Query object per compilation
 *   c2arrayCacheNewQuery — PSR-6 array query cache, fresh Query per compilation
 *   c3reusedQuery      — same Query object reused (compilation happens once)
 * Boot probes: EntityManager construction with attribute metadata, uncached
 * versus metadata-cached.
 *
 * Usage: php bin/orm-compile-cost.php [--distinct=10] [--reps=20] [--cycles=5] [--out=path]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/** Minimal PSR-6 in-memory pool — the "compilation artifact cache" under test. */
final class ProbeArrayItem implements CacheItemInterface
{
    public function __construct(
        private readonly string $key,
        public mixed $value = null,
        public bool $hit = false,
    ) {
    }
    public function getKey(): string
    {
        return $this->key;
    }
    public function get(): mixed
    {
        return $this->value;
    }
    public function isHit(): bool
    {
        return $this->hit;
    }
    public function set(mixed $value): static
    {
        $this->value = $value;
        return $this;
    }
    public function expiresAt(?DateTimeInterface $expiration): static
    {
        return $this;
    }
    public function expiresAfter(DateInterval|int|null $time): static
    {
        return $this;
    }
}

final class ProbeArrayPool implements CacheItemPoolInterface
{
    /** @var array<string,mixed> */
    public array $store = [];
    public int $hits = 0;
    public int $misses = 0;

    public function getItem(string $key): CacheItemInterface
    {
        if (array_key_exists($key, $this->store)) {
            $this->hits++;
            return new ProbeArrayItem($key, $this->store[$key], true);
        }
        $this->misses++;
        return new ProbeArrayItem($key);
    }
    /** @param array<string> $keys */
    public function getItems(array $keys = []): iterable
    {
        foreach ($keys as $key) {
            yield $key => $this->getItem($key);
        }
    }
    public function hasItem(string $key): bool
    {
        return array_key_exists($key, $this->store);
    }
    public function clear(): bool
    {
        $this->store = [];
        return true;
    }
    public function deleteItem(string $key): bool
    {
        unset($this->store[$key]);
        return true;
    }
    /** @param array<string> $keys */
    public function deleteItems(array $keys): bool
    {
        foreach ($keys as $key) {
            unset($this->store[$key]);
        }
        return true;
    }
    public function save(CacheItemInterface $item): bool
    {
        $this->store[$item->getKey()] = $item->get();
        return true;
    }
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }
    public function commit(): bool
    {
        return true;
    }
}

$options = getopt('', ['distinct::', 'reps::', 'cycles::', 'out::']);
$distinct = (int) ($options['distinct'] ?? 10);
$reps = (int) ($options['reps'] ?? 20);
$cycles = (int) ($options['cycles'] ?? 5);
$out = $options['out'] ?? $root . '/benchmarks/results/orm-compile-cost.json';

$entityDir = $root . '/src/DoctrineUow/Entity';

$bootEm = static function (?CacheItemPoolInterface $metadataCache) use ($entityDir): EntityManager {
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
    $config = ORMSetup::createAttributeMetadataConfiguration([$entityDir], true);
    $config->enableNativeLazyObjects(true);
    if ($metadataCache !== null) {
        $config->setMetadataCache($metadataCache);
    }
    return new EntityManager($connection, $config);
};

// K distinct realistic DQL shapes over the entity graph.
$makeDql = static function (int $k): array {
    $dql = [];
    for ($i = 0; $i < $k; $i++) {
        $shape = match ($i % 5) {
            0 => "SELECT p FROM HeavyWorld\DoctrineUow\Entity\Product p WHERE p.id = :id",
            1 => "SELECT o FROM HeavyWorld\DoctrineUow\Entity\Order o WHERE o.customerId = :id ORDER BY o.id DESC",
            2 => "SELECT sl FROM HeavyWorld\DoctrineUow\Entity\StockLevel sl WHERE sl.productId = :id",
            3 => "SELECT COUNT(o.id) FROM HeavyWorld\DoctrineUow\Entity\Order o WHERE o.customerId = :id",
            default => "SELECT ol FROM HeavyWorld\DoctrineUow\Entity\OrderLine ol JOIN ol.order o WHERE o.id = :id",
        };
        // Distinct parameter names make K iterations yield K distinct DQL strings.
        $dql[] = str_replace(':id', ':id' . $i, $shape);
    }
    return $dql;
};

$probeNs = 'HeavyWorld\\DoctrineUow\\Entity';
// Verify at least one entity class exists before measuring.
$emCheck = $bootEm(null);
$productMeta = $emCheck->getClassMetadata($probeNs . '\\Product');
unset($emCheck);

$results = ['boot' => [], 'compile' => []];

// --- Boot probes: metadata construction cost per fresh EntityManager ---
foreach (['uncached' => null, 'metadataCached' => new ProbeArrayPool()] as $label => $metaCache) {
    $times = [];
    for ($c = 0; $c < $cycles; $c++) {
        $start = hrtime(true);
        $em = $bootEm($metaCache);
        // Force metadata construction for the entity graph.
        foreach (['Product', 'Order', 'OrderLine', 'Customer', 'StockLevel', 'Category', 'Warehouse', 'Payment', 'StockMovement'] as $entity) {
            $em->getClassMetadata($probeNs . '\\' . $entity);
        }
        $times[] = (hrtime(true) - $start) / 1e6;
        unset($em);
    }
    sort($times);
    $results['boot'][$label] = ['medianMs' => round($times[intdiv(count($times), 2)], 3), 'minMs' => round(min($times), 3), 'maxMs' => round(max($times), 3)];
}

// --- Compilation probes ---
$dql = $makeDql($distinct);
foreach (['c1noCacheNewQuery', 'c2arrayCacheNewQuery', 'c3reusedQuery'] as $variant) {
    $times = [];
    $cacheStats = ['hits' => 0, 'misses' => 0];
    for ($c = 0; $c < $cycles; $c++) {
        $pool = new ProbeArrayPool();
        $em = $bootEm(null);
        if ($variant === 'c2arrayCacheNewQuery') {
            $em->getConfiguration()->setQueryCache($pool);
        }
        // Force metadata once per cycle — compilation measurement isolates parsing.
        $em->getClassMetadata($probeNs . '\\Product');
        $queries = [];
        if ($variant === 'c3reusedQuery') {
            foreach ($dql as $q) {
                $queries[] = $em->createQuery($q);
            }
        }
        $start = hrtime(true);
        for ($rep = 0; $rep < $reps; $rep++) {
            foreach ($dql as $k => $q) {
                $query = $variant === 'c3reusedQuery' ? $queries[$k] : $em->createQuery($q);
                $query->setParameter('id' . $k, 1);
                $query->getSQL();
            }
        }
        $times[] = ((hrtime(true) - $start) / 1e6) / ($reps * $distinct);
        if ($variant === 'c2arrayCacheNewQuery' && $c === 0) {
            $cacheStats = ['hits' => $pool->hits, 'misses' => $pool->misses];
        }
        unset($em, $queries);
    }
    sort($times);
    $results['compile'][$variant] = [
        'medianMsPerCompilation' => round($times[intdiv(count($times), 2)], 4),
        'minMs' => round(min($times), 4),
        'maxMs' => round(max($times), 4),
        'cacheEvidence' => $cacheStats,
        'totalCompilationsPerCycle' => $reps * $distinct,
        'distinctShapes' => $distinct,
    ];
}

$versions = [];
$composer = json_decode((string) file_get_contents($root . '/composer.lock'), true);
foreach ($composer['packages'] ?? [] as $pkg) {
    if (in_array($pkg['name'], ['doctrine/orm', 'doctrine/dbal'], true)) {
        $versions[$pkg['name']] = $pkg['version'];
    }
}

$artifact = [
    'suite' => 'orm-compile-cost',
    'php' => PHP_VERSION,
    'versions' => $versions,
    'cycles' => $cycles,
    'distinctShapes' => $distinct,
    'repsPerShape' => $reps,
    'results' => $results,
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'wrote ' . $out . "\n";
foreach ($results['boot'] as $label => $r) {
    echo "boot $label: {$r['medianMs']} ms\n";
}
foreach ($results['compile'] as $v => $r) {
    echo "$v: {$r['medianMsPerCompilation']} ms/compilation" . json_encode($r['cacheEvidence']) . "\n";
}
