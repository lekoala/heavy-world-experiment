<?php

declare(strict_types=1);

use HeavyWorld\DoctrineUow\DoctrineWorld;
use HeavyWorld\DoctrineUow\Entity\Customer;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\ScopedCache\CachedStore;
use HeavyWorld\ScopedCache\CachePolicy;
use HeavyWorld\ScopedCache\ScopedCache;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;
use Kaly\Db\Database;
use Kaly\Db\QueryRecorder;
use Kaly\Db\TransactionManager;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['out::']);
$out = (string) ($options['out'] ?? 'benchmarks/results/scoped-cache-correctness.json');
$started = microtime(true);

$schemaName = 'sc_' . bin2hex(random_bytes(4));
$recorder = new TransactionTaxRecorder();
$schema = TransactionCostSchema::create($schemaName, $recorder);

$artifact = [
    'suite' => 'scoped-cache-correctness',
    'generatedAt' => gmdate('c'),
    'environment' => [
        'php' => PHP_VERSION,
        'kalyDb' => Composer\InstalledVersions::getVersion('lekoala/kaly-db'),
    ],
];

/**
 * One correctness cell: a fresh cache scope, a scripted operation sequence and
 * ground-truth verification through uncached SQL after the sequence.
 *
 * Every scenario returns an observation array:
 *  - verdict: pass|fail|info (info = freshness observation, not a correctness contract)
 *  - detail: scenario-specific evidence
 */

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';

try {
    $services = $schema->services('t1');
    (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed(WorldProfile::small());

    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('SET search_path TO ' . $schemaName);
    $queryRecorder = new QueryRecorder();
    $db = new Database($pdo, observer: $queryRecorder->record(...));
    $transactions = new TransactionManager($db);

    // Uncached ground truth reader.
    $truth = static function (string $sql, array $params = []) use ($db): mixed {
        return $db->fetchOne($sql, $params);
    };

    $sequence = 0;
    $unique = static function () use (&$sequence): string {
        return 'c1-' . (++$sequence) . '-' . bin2hex(random_bytes(3));
    };

    /**
     * Scenario definitions. Each receives a factory producing the cell context
     * and returns the observation. Context: ['store','cache','policy','transactions','queryRecorder','db','unique','truth','spawnExternal'].
     */
    $scenarios = [];

    // 1. read → read: legitimate reuse.
    $scenarios['readRead'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $email = $ctx['unique']() . '@example.com';
        $id = $store->createCustomer($email, 'Reuse');
        $first = $store->customer($id);
        $second = $store->customer($id);
        return [
            'verdict' => $first === $second && $first !== null && $first['name'] === 'Reuse' ? 'pass' : 'fail',
            'detail' => ['identical' => $first === $second],
        ];
    };

    // 2. missing value → create → read: negative-result invalidation.
    $scenarios['missingCreateRead'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $email = $ctx['unique']() . '@example.com';
        $before = $store->customerByEmail($email);
        $store->createCustomer($email, 'Negative');
        $after = $store->customerByEmail($email);
        $stale = $after === null;
        return [
            'verdict' => $before === null && $after !== null ? 'pass' : 'fail',
            'detail' => ['staleNegative' => $stale],
        ];
    };

    // 3. read → update → read: read-your-writes.
    $scenarios['readUpdateRead'] = static function (array $ctx): array {
        $store = $ctx['store'];
        // Unrelated noise entries: coarse invalidation pays for them, targeted
        // invalidation does not. This is where the maintenance-work difference
        // between S3 and S4 is measured.
        $noiseIds = [];
        foreach (['n1', 'n2'] as $noise) {
            $noiseIds[] = $store->createCustomer($ctx['unique']() . '-' . $noise . '@example.com', 'Noise');
        }
        foreach ($noiseIds as $noiseId) {
            $store->customer($noiseId);
        }
        $email = $ctx['unique']() . '@example.com';
        $id = $store->createCustomer($email, 'Before');
        $store->customer($id);
        $store->renameCustomer($id, 'After');
        $read = $store->customer($id);
        // Repopulating a noise entry after invalidation costs extra queries.
        $store->customer($noiseIds[0]);
        $stats = $ctx['cache']->stats();
        return [
            'verdict' => $read !== null && $read['name'] === 'After' ? 'pass' : 'fail',
            'detail' => [
                'staleValue' => $read !== null && $read['name'] !== 'After',
                'unaffectedEntriesDiscarded' => $stats['unaffectedDiscarded'],
                'noiseRepopulated' => $stats['misses'] >= 4,
            ],
        ];
    };

    // 4. read → delete → read: stale positive result.
    $scenarios['readDeleteRead'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $email = $ctx['unique']() . '@example.com';
        $id = $store->createCustomer($email, 'Gone');
        $store->customer($id);
        $store->deleteCustomer($id);
        $read = $store->customer($id);
        return [
            'verdict' => $read === null ? 'pass' : 'fail',
            'detail' => ['stalePositive' => $read !== null],
        ];
    };

    // 5. list → insert → list: collection invalidation.
    $scenarios['listInsertList'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $before = count($store->activeProducts());
        $sku = $ctx['unique']();
        $store->createProduct($sku, 'New product', 1, 1000);
        $after = count($store->activeProducts());
        return [
            'verdict' => $after === $before + 1 ? 'pass' : 'fail',
            'detail' => ['staleMembership' => $after !== $before + 1, 'before' => $before, 'after' => $after],
        ];
    };

    // 6. count → mutation → count: derived-result invalidation.
    $scenarios['countMutationCount'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $sku = $ctx['unique']();
        $productId = $store->createProduct($sku, 'Doomed', 1, 500);
        $before = $store->activeProductCount();
        $store->deactivateProduct($productId, $sku);
        $after = $store->activeProductCount();
        return [
            'verdict' => $after === $before - 1 ? 'pass' : 'fail',
            'detail' => ['staleDerived' => $after !== $before - 1, 'before' => $before, 'after' => $after],
        ];
    };


    // read by email → update by id → read by email: alias invalidation.
    $scenarios['aliasUpdateRead'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $email = $ctx['unique']() . '@example.com';
        $id = $store->createCustomer($email, 'Before');
        $store->customerByEmail($email);
        $store->renameCustomer($id, 'After');
        $read = $store->customerByEmail($email);
        return [
            'verdict' => $read !== null && $read['name'] === 'After' ? 'pass' : 'fail',
            'detail' => ['staleAlias' => $read !== null && $read['name'] !== 'After'],
        ];
    };

    // read by email → delete by id → read by email: alias invalidation on delete.
    $scenarios['aliasDeleteRead'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $email = $ctx['unique']() . '@example.com';
        $id = $store->createCustomer($email, 'Gone');
        $store->customerByEmail($email);
        $store->deleteCustomer($id);
        $read = $store->customerByEmail($email);
        return [
            'verdict' => $read === null ? 'pass' : 'fail',
            'detail' => ['staleAliasPositive' => $read !== null],
        ];
    };

    // negative read by id → explicit-id creation → read by id: negative ids are cacheable.
    $scenarios['missingIdCreateRead'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $probeId = 900000 + random_int(0, 99999);
        // Skip the id if a previous cell happened to use it.
        while ($ctx['truth']('SELECT id FROM customers WHERE id = ?', [$probeId]) !== null) {
            $probeId++;
        }
        $before = $store->customer($probeId);
        $store->createCustomerWithId($probeId, $ctx['unique']() . '@example.com', 'Imported');
        $after = $store->customer($probeId);
        return [
            'verdict' => $before === null && $after !== null ? 'pass' : 'fail',
            'detail' => ['staleNegativeById' => $after === null],
        ];
    };

    // 7. write → cached read → rollback → read: abandoned transactional state.
    $scenarios['writeRollbackRead'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $transactions = $ctx['transactions'];
        $email = $ctx['unique']() . '@example.com';
        $id = $store->createCustomer($email, 'Original');
        $store->customer($id); // populate before the transaction
        $transactions->begin();
        $discarded = 0;
        try {
            $store->renameCustomer($id, 'RolledBack');
            $insideTx = $store->customer($id);
        } finally {
            $transactions->rollBack();
            $discarded = $store->rollback();
        }
        $final = $store->customer($id);
        $truth = $ctx['truth']('SELECT name FROM customers WHERE id = ?', [$id]);
        $correct = $final !== null && $truth !== null && $final['name'] === (string) $truth['name'];
        $reflectsRolledBack = $final !== null && $final['name'] === 'RolledBack';
        // Two distinct correctness questions: does the in-transaction read see
        // the transaction's own writes (read-your-writes inside the boundary),
        // and does the post-rollback read reflect committed truth.
        $insideTxCorrect = $insideTx !== null && $insideTx['name'] === 'RolledBack';
        return [
            'verdict' => $correct && !$reflectsRolledBack ? 'pass' : 'fail',
            'detail' => [
                'reflectsRolledBackState' => $reflectsRolledBack,
                'entriesDiscardedOnRollback' => $discarded,
                'insideTxValue' => $insideTx['name'] ?? null,
                'insideTxCorrect' => $insideTxCorrect,
            ],
        ];
    };

    // 8. savepoint → write → read → rollback to savepoint: nested recovery.
    $scenarios['savepointRollbackRead'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $transactions = $ctx['transactions'];
        $email = $ctx['unique']() . '@example.com';
        $id = $store->createCustomer($email, 'Original');
        $store->customer($id);
        $transactions->begin();
        $discarded = 0;
        try {
            $transactions->createSavepoint('sp1');
            $store->renameCustomer($id, 'NestedRolledBack');
            $insideTx = $store->customer($id);
            $transactions->rollbackToSavepoint('sp1');
            // Conservative wiring: a partial rollback must also dispose, because
            // entries populated after the savepoint reflect abandoned state.
            $discarded = $store->rollback();
            $transactions->releaseSavepoint('sp1');
            $transactions->commit();
            $store->commit();
        } catch (Throwable $e) {
            $transactions->rollBack();
            $store->rollback();
            throw $e;
        }
        $final = $store->customer($id);
        $reflectsRolledBack = $final !== null && $final['name'] === 'NestedRolledBack';
        $correct = $final !== null && $final['name'] === 'Original';
        return [
            'verdict' => $correct && !$reflectsRolledBack ? 'pass' : 'fail',
            'detail' => [
                'reflectsRolledBackState' => $reflectsRolledBack,
                'entriesDiscardedOnRollback' => $discarded,
                'insideTxValue' => $insideTx['name'] ?? null,
                'insideTxCorrect' => ($insideTx['name'] ?? null) === 'NestedRolledBack',
            ],
        ];
    };

    // 9. read → concurrent external commit → read: scope consistency vs freshness.
    // Informational: scoped caches trade freshness for within-scope consistency.
    $scenarios['concurrentExternalCommit'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $email = $ctx['unique']() . '@example.com';
        $id = $store->createCustomer($email, 'Local');
        $store->customer($id);
        // External committed mutation on an independent connection.
        $external = $ctx['spawnExternal']();
        $external->exec('UPDATE customers SET name = ' . $external->quote('External') . ' WHERE id = ' . (int) $id);
        $read = $store->customer($id);
        return [
            'verdict' => 'info',
            'detail' => ['seesExternalCommit' => $read !== null && $read['name'] === 'External'],
        ];
    };

    // 10. scope A → scope B in the same process: cross-scope leakage.
    // Run twice by the harness: isolated scopes (correct) and a shared-cache
    // negative control (leak demonstrated).
    $scenarios['crossScopeLeakage'] = static function (array $ctx): array {
        $storeA = $ctx['store'];
        $email = $ctx['unique']() . '@example.com';
        $id = $storeA->createCustomer($email, 'ScopeA');
        $storeA->customer($id);
        // Mutation through an independent connection.
        $external = $ctx['spawnExternal']();
        $external->exec('UPDATE customers SET name = ' . $external->quote('Committed') . ' WHERE id = ' . (int) $id);
        // Scope B: a fresh cache — or the same one for the negative control.
        $cacheB = $ctx['shareCache'] ? $ctx['cache'] : new ScopedCache();
        $storeB = new CachedStore($ctx['db'], $cacheB, $ctx['policy']);
        $readB = $storeB->customer($id);
        $leak = $readB !== null && $readB['name'] === 'ScopeA';
        return [
            'verdict' => 'info',
            'detail' => [
                'leakedStaleValue' => $leak,
                'seesCommittedValue' => $readB !== null && $readB['name'] === 'Committed',
                'shared' => $ctx['shareCache'],
            ],
        ];
    };

    // 11. permission check → membership change → permission check: stale authorization.
    $scenarios['staleAuthorization'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $sku = $ctx['unique']();
        $productId = $store->createProduct($sku, 'Restricted', 1, 100);
        $before = $store->canPurchase($sku);
        $store->deactivateProduct($productId, $sku);
        $after = $store->canPurchase($sku);
        return [
            'verdict' => $before === true && $after === false ? 'pass' : 'fail',
            'detail' => ['incorrectDecision' => $after !== false],
        ];
    };

    // 12. stable facts: category reads cached by stable-only policies remain correct.
    $scenarios['stableFactReuse'] = static function (array $ctx): array {
        $store = $ctx['store'];
        $first = $store->categoryName(1);
        $second = $store->categoryName(1);
        return [
            'verdict' => $first !== null && $first === $second ? 'pass' : 'fail',
            'detail' => ['identical' => $first === $second],
        ];
    };

    $spawnExternal = static function () use ($dsn, $user, $password, $schemaName): PDO {
        $external = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $external->exec('SET search_path TO ' . $schemaName);
        $external->exec('SET default_transaction_isolation = ' . $external->quote('read committed'));
        return $external;
    };

    $cells = [];
    foreach (CachePolicy::cases() as $policy) {
        foreach ($scenarios as $scenarioName => $scenario) {
            $sharedModes = $scenarioName === 'crossScopeLeakage' ? [false, true] : [false];
            foreach ($sharedModes as $shareCache) {
                $cache = new ScopedCache();
                $store = new CachedStore($db, $cache, $policy);
                $ctx = [
                    'store' => $store,
                    'cache' => $cache,
                    'policy' => $policy,
                    'transactions' => $transactions,
                    'db' => $db,
                    'unique' => $unique,
                    'truth' => $truth,
                    'spawnExternal' => $spawnExternal,
                    'shareCache' => $shareCache,
                ];
                $report = $queryRecorder->capture(static function () use ($scenario, $ctx, &$observation): void {
                    $observation = $scenario($ctx);
                });
                $stats = $cache->stats();
                $cells[] = [
                    'policy' => $policy->value,
                    'scenario' => $scenarioName,
                    'sharedCache' => $shareCache,
                    'verdict' => $observation['verdict'],
                    'detail' => $observation['detail'],
                    'cache' => $stats,
                    'sqlCount' => $report->queryCount(),
                ];
            }
        }
    }
    // Doctrine identity-map probe: documents that the EntityManager is itself
    // an S1-like scoped cache — repeated reads return the same instance even
    // after an external committed mutation, and only clearing the manager
    // re-fetches fresh state. This baseline behavior must not be attributed
    // to any additional cache layer.
    [$doctrineWorld] = DoctrineWorld::connect($schemaName);
    $em = $doctrineWorld->em;
    $probeEmail = $unique() . '@example.com';
    $probeId = (int) $db->fetchValue('INSERT INTO customers (email, name) VALUES (?, ?) RETURNING id', [$probeEmail, 'Before']);
    $first = $em->find(Customer::class, $probeId);
    $externalPdo = $spawnExternal();
    $externalPdo->exec('UPDATE customers SET name = ' . $externalPdo->quote('ExternalChange') . ' WHERE id = ' . $probeId);
    $second = $em->find(Customer::class, $probeId);
    $sameInstance = $first === $second;
    $staleInsideEm = $second instanceof Customer && $second->name !== 'ExternalChange';
    $em->clear();
    $third = $em->find(Customer::class, $probeId);
    $freshAfterClear = $third instanceof Customer && $third->name === 'ExternalChange';
    $newInstanceAfterClear = $third !== null && $third !== $first;
    // refresh() keeps the PHP identity while reloading the data — the middle
    // line of the identity/freshness matrix.
    $externalPdo->exec('UPDATE customers SET name = ' . $externalPdo->quote('Refreshed') . ' WHERE id = ' . $probeId);
    $beforeRefresh = $third;
    $em->refresh($beforeRefresh);
    $refreshKeepsIdentity = $beforeRefresh === $third;
    $refreshUpdatesData = $beforeRefresh->name === 'Refreshed';

    // Memoized-entity divergence: a Doctrine entity stored in an additional
    // scoped cache survives clear() of the EntityManager — the two lifecycles
    // diverge, and the cached copy keeps serving detached, possibly stale state.
    $externalPdo->exec('UPDATE customers SET name = ' . $externalPdo->quote('PostClear') . ' WHERE id = ' . $probeId);
    $memoCache = new ScopedCache();
    $detachedKey = 'entity:customer:' . $probeId;
    $hit = $memoCache->lookup($detachedKey);
    if (!$hit['found']) {
        $memoCache->put($detachedKey, $beforeRefresh);
    }
    $em->clear();
    $freshInstance = $em->find(Customer::class, $probeId);
    $servedFromCache = $memoCache->lookup($detachedKey);
    $cachedEntity = is_array($servedFromCache) ? $servedFromCache['value'] : null;
    $divergence = [
        'emRefetchesFreshAfterClear' => $freshInstance instanceof Customer && $freshInstance->name === 'PostClear',
        'cacheServesOriginalInstance' => $cachedEntity === $beforeRefresh,
        'cachedInstanceIsDetached' => $cachedEntity instanceof Customer && !$em->contains($cachedEntity),
        'cachedInstanceHoldsStaleName' => $cachedEntity instanceof Customer && $cachedEntity->name !== 'PostClear',
    ];

    $artifact['doctrineIdentityMapProbe'] = [
        'sameInstanceAcrossReads' => $sameInstance,
        'staleAfterExternalCommit' => $staleInsideEm,
        'freshAfterClear' => $freshAfterClear,
        'newInstanceAfterClear' => $newInstanceAfterClear,
        'refreshKeepsIdentity' => $refreshKeepsIdentity,
        'refreshUpdatesData' => $refreshUpdatesData,
        'memoizedEntityDivergence' => $divergence,
    ];
    $doctrineWorld->connection->close();

    $artifact['cells'] = $cells;
} finally {
    $schema->drop();
}

$artifact['wallMs'] = round((microtime(true) - $started) * 1000, 1);

$dir = dirname($out);
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ', $out, "\n";
