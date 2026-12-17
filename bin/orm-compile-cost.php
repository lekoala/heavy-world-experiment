<?php

declare(strict_types=1);

/**
 * Query compilation lifecycle (C4.2): ORM metadata construction and DQL-to-SQL
 * compilation costs, repeated versus cached versus reused. This measures ORM
 * query compilation only — never PostgreSQL execution planning and never
 * cached query results.
 *
 * Cache control is explicit everywhere: ORMSetup dev mode silently installs an
 * in-process ArrayAdapter for metadata AND query caches, so an uncontrolled
 * "uncached" variant is already cached. Metadata boot cost is measured in
 * fresh child processes (the PHP-FPM per-request model) — in-process reuse is
 * never generalized to cross-request cache performance.
 *
 * Compile variants (in-process repetition probes, labeled as such):
 *   c1noCacheNewQuery  — query cache null + useQueryCache(false), fresh Query per compilation
 *   c2arrayCacheNewQuery — explicit ArrayAdapter query cache, fresh Query per compilation
 *   c3reusedQuery      — same Query object reused (compilation happens once)
 *
 * Usage: php bin/orm-compile-cost.php [--distinct=10] [--reps=20] [--cycles=5] [--out=path]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

$options = getopt('', ['distinct::', 'reps::', 'cycles::', 'out::']);
$distinct = (int) ($options['distinct'] ?? 10);
$reps = (int) ($options['reps'] ?? 20);
$cycles = (int) ($options['cycles'] ?? 5);
$out = $options['out'] ?? $root . '/benchmarks/results/orm-compile-cost.json';


/** Minimal instrumented PSR-6 pool: hit/miss counting at the cache boundary. */
final class ProbeCacheItem implements \Psr\Cache\CacheItemInterface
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

final class ProbeCachePool implements \Psr\Cache\CacheItemPoolInterface
{
    /** @var array<string,mixed> */
    public array $store = [];
    public int $hits = 0;
    public int $misses = 0;

    public function getItem(string $key): \Psr\Cache\CacheItemInterface
    {
        if (array_key_exists($key, $this->store)) {
            $this->hits++;
            return new ProbeCacheItem($key, $this->store[$key], true);
        }
        $this->misses++;
        return new ProbeCacheItem($key);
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
    public function save(\Psr\Cache\CacheItemInterface $item): bool
    {
        $this->store[$item->getKey()] = $item->get();
        return true;
    }
    public function saveDeferred(\Psr\Cache\CacheItemInterface $item): bool
    {
        return $this->save($item);
    }
    public function commit(): bool
    {
        return true;
    }
}

$entityDir = $root . '/src/DoctrineUow/Entity';
$probeNs = 'HeavyWorld\\DoctrineUow\\Entity';

$connect = static function (): mixed {
    $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
    $parts = [];
    foreach (explode(';', (string) preg_replace('/^pgsql:/', '', $dsn)) as $part) {
        [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
        $parts[$key] = $value;
    }
    return DriverManager::getConnection([
        'driver' => 'pdo_pgsql',
        'host' => $parts['host'] ?? '127.0.0.1',
        'port' => (int) ($parts['port'] ?? 55432),
        'dbname' => $parts['dbname'] ?? 'heavy_world_test',
        'user' => getenv('HEAVY_WORLD_USER') ?: 'heavy',
        'password' => getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
    ]);
};

$makeEm = static function (bool $withArrayQueryCache) use ($entityDir, $connect): array {
    // A plain Configuration has no caches at all: every cache is an explicit
    // opt-in per variant, unlike ORMSetup dev mode.
    $config = new Configuration();
    $config->setMetadataDriverImpl(new AttributeDriver([$entityDir]));
    $config->enableNativeLazyObjects(true);
    $queryCachePool = null;
    if ($withArrayQueryCache) {
        $queryCachePool = new ArrayAdapter();
        $config->setQueryCache($queryCachePool);
    }
    $em = new EntityManager($connect(), $config);
    return [$em, $queryCachePool];
};

// ---- Boot probes in fresh child processes ----
$bootChild = static function (string $mode, ?string $cacheDir) use ($root): float {
    $cmd = [PHP_BINARY, $root . '/bin/orm-boot-probe.php', $mode];
    if ($cacheDir !== null) {
        $cmd[] = $cacheDir;
    }
    $proc = proc_open(
        implode(' ', array_map('escapeshellarg', $cmd)),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    proc_close($proc);
    $decoded = json_decode((string) $stdout, true);
    if (!is_array($decoded) || !isset($decoded['bootMs'])) {
        throw new RuntimeException('boot probe failed: ' . $stderr . $stdout);
    }
    return (float) $decoded['bootMs'];
};

$results = ['boot' => [], 'compile' => []];

foreach (['none', 'filesystemCold', 'filesystemWarm'] as $bootVariant) {
    $times = [];
    $cacheDir = null;
    if ($bootVariant !== 'none') {
        $cacheDir = sys_get_temp_dir() . '/orm-meta-' . bin2hex(random_bytes(4));
        mkdir($cacheDir, 0777, true);
        if ($bootVariant === 'filesystemWarm') {
            // Prime the persistent cache in a first process — the measured
            // processes then retrieve rather than construct.
            $bootChild('filesystem', $cacheDir);
        }
    }
    for ($c = 0; $c < $cycles; $c++) {
        if ($bootVariant === 'filesystemCold' && $c > 0) {
            // Cold means empty cache: reset between cycles.
            foreach (glob($cacheDir . '/*') ?: [] as $f) {
                is_dir($f) ? exec('rm -rf ' . escapeshellarg($f)) : unlink($f);
            }
        }
        $times[] = $bootChild($bootVariant === 'none' ? 'none' : 'filesystem', $cacheDir);
    }
    sort($times);
    $results['boot'][$bootVariant] = [
        'medianMs' => round($times[intdiv(count($times), 2)], 3),
        'perCycleMs' => array_map(static fn(float $t): float => round($t, 3), $times),
        'model' => 'fresh-process-per-measurement (PHP-FPM request model)',
    ];
    if ($cacheDir !== null) {
        exec('rm -rf ' . escapeshellarg($cacheDir));
    }
}

// ---- Compilation probes (in-process repetition, labeled) ----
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

$dql = $makeDql($distinct);
foreach (['c1noCacheNewQuery', 'c2arrayCacheNewQuery', 'c3reusedQuery'] as $variant) {
    $times = [];
    $cacheStats = ['hits' => 0, 'misses' => 0];
    for ($c = 0; $c < $cycles; $c++) {
        [$em, $pool] = $makeEm($variant === 'c2arrayCacheNewQuery');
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
                if ($variant === 'c1noCacheNewQuery') {
                    $query->useQueryCache(false);
                }
                $query->setParameter('id' . $k, 1);
                $query->getSQL();
            }
        }
        $times[] = ((hrtime(true) - $start) / 1e6) / ($reps * $distinct);
        unset($em, $queries);
    }
    sort($times);
    // ArrayAdapter hit accounting is not exposed; measure structurally by
    // parsing fresh vs repeated in a dedicated evidence run below.
    $results['compile'][$variant] = [
        'medianMsPerCompilation' => round($times[intdiv(count($times), 2)], 4),
        'perCycleMs' => array_map(static fn(float $t): float => round($t, 4), $times),
        'totalCompilationsPerCycle' => $reps * $distinct,
        'distinctShapes' => $distinct,
        'model' => 'in-process repetition — not a cross-request cache measurement',
    ];
}

// Structural evidence for the query cache: instrumented pool counting
// hits/misses at the PSR-6 boundary on one dedicated cycle.
$probePool = new ProbeCachePool();
{
    $config = new Configuration();
    $config->setMetadataDriverImpl(new AttributeDriver([$entityDir]));
    $config->enableNativeLazyObjects(true);
    $config->setQueryCache($probePool);
    $em = new EntityManager($connect(), $config);
    $em->getClassMetadata($probeNs . '\\Product');
    for ($rep = 0; $rep < $reps; $rep++) {
        foreach ($dql as $k => $q) {
            $query = $em->createQuery($q);
            $query->setParameter('id' . $k, 1);
            $query->getSQL();
        }
    }
    $results['compileCacheEvidence'] = [
        'hits' => $probePool->hits,
        'misses' => $probePool->misses,
        'expectedHits' => $distinct * $reps - $distinct,
        'expectedMisses' => $distinct,
    ];
}

// Query cache with useQueryCache(false) must produce zero cache traffic.
$probePool2 = new ProbeCachePool();
{
    $config = new Configuration();
    $config->setMetadataDriverImpl(new AttributeDriver([$entityDir]));
    $config->enableNativeLazyObjects(true);
    $config->setQueryCache($probePool2);
    $em = new EntityManager($connect(), $config);
    $em->getClassMetadata($probeNs . '\\Product');
    foreach ($dql as $k => $q) {
        $query = $em->createQuery($q);
        $query->useQueryCache(false);
        $query->setParameter('id' . $k, 1);
        $query->getSQL();
    }
    $results['uncachedEvidence'] = [
        'cacheTouchesWithUseQueryCacheFalse' => $probePool2->hits + $probePool2->misses,
    ];
}

$versions = [];
$composer = json_decode((string) file_get_contents($root . '/composer.lock'), true);
foreach (array_merge($composer['packages'] ?? [], $composer['packages-dev'] ?? []) as $pkg) {
    if (in_array($pkg['name'], ['doctrine/orm', 'doctrine/dbal', 'symfony/cache'], true)) {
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
    if (isset($r['medianMsPerCompilation'])) {
        echo "$v: {$r['medianMsPerCompilation']} ms/compilation\n";
    }
}
echo 'cache evidence: ' . json_encode($results['compileCacheEvidence']) . "\n";
echo 'uncached evidence: ' . json_encode($results['uncachedEvidence']) . "\n";
