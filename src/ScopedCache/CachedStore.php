<?php

declare(strict_types=1);

namespace HeavyWorld\ScopedCache;

use Kaly\Db\Database;

/**
 * Experiment-local cached data store over the Heavy World catalog and customer
 * tables. Read paths are cache-aside; write paths compute the keys they affect
 * and apply the configured invalidation policy. Transaction-aware mode queues
 * invalidations until commit and discards the cache on rollback — the wiring
 * an application would perform in its transaction boundary, driven here by the
 * harness.
 */
final class CachedStore
{
    public function __construct(
        private readonly Database $db,
        private readonly ScopedCache $cache,
        private readonly CachePolicy $policy,
    ) {}

    // ---- read paths -------------------------------------------------------

    /** @return array<string,mixed>|null */
    public function customer(int $id): ?array
    {
        return $this->cached('customer:' . $id, 'mutable', function () use ($id): ?array {
            $row = $this->db->fetchOne('SELECT id, email, name FROM customers WHERE id = ?', [$id]);
            return $row === null ? null : ['id' => (int) $row['id'], 'email' => (string) $row['email'], 'name' => (string) $row['name']];
        });
    }

    /** @return array<string,mixed>|null */
    public function customerByEmail(string $email): ?array
    {
        return $this->cached('customerByEmail:' . $email, 'mutable', function () use ($email): ?array {
            $row = $this->db->fetchOne('SELECT id, email, name FROM customers WHERE email = ?', [$email]);
            return $row === null ? null : ['id' => (int) $row['id'], 'email' => (string) $row['email'], 'name' => (string) $row['name']];
        });
    }

    /** @return list<array<string,mixed>> */
    public function activeProducts(): array
    {
        return $this->cached('activeProducts:list', 'mutable', function (): array {
            return $this->db->fetchAll('SELECT id, sku, name, price_minor FROM products WHERE active = TRUE ORDER BY id');
        });
    }

    public function activeProductCount(): int
    {
        return $this->cached('activeProducts:count', 'mutable', function (): int {
            return (int) $this->db->fetchValue('SELECT count(*) FROM products WHERE active = TRUE');
        });
    }

    /** Authorization-style derived decision: membership in the purchasable set. */
    public function canPurchase(string $sku): bool
    {
        return $this->cached('canPurchase:' . $sku, 'mutable', function () use ($sku): bool {
            $row = $this->db->fetchOne('SELECT active FROM products WHERE sku = ?', [$sku]);
            return $row !== null && (bool) $row['active'];
        });
    }

    /** Explicitly stable fact: category names are immutable reference data in this schema. */
    public function categoryName(int $id): ?string
    {
        return $this->cached('category:' . $id, 'stable', function () use ($id): ?string {
            $row = $this->db->fetchOne('SELECT name FROM categories WHERE id = ?', [$id]);
            return $row === null ? null : (string) $row['name'];
        });
    }

    // ---- write paths ------------------------------------------------------

    public function renameCustomer(int $id, string $name): void
    {
        // Invalidation must follow the semantic dependencies of the data, not
        // only the key of the writing method: the same customer is cached under
        // its id and under its email alias. RETURNING lets the write path
        // discover every alias it affects.
        $row = $this->db->fetchOne('UPDATE customers SET name = ? WHERE id = ? RETURNING email', [$name, $id]);
        $keys = ['customer:' . $id];
        if (is_array($row)) {
            $keys[] = 'customerByEmail:' . (string) $row['email'];
        }
        $this->mutated($keys);
    }

    public function createCustomer(string $email, string $name): int
    {
        $id = (int) $this->db->fetchValue('INSERT INTO customers (email, name) VALUES (?, ?) RETURNING id', [$email, $name]);
        // A negative entry cached before creation becomes stale the moment the
        // row exists: creation must invalidate the negative key.
        $this->mutated(['customerByEmail:' . $email]);
        return $id;
    }

    public function deleteCustomer(int $id): void
    {
        $row = $this->db->fetchOne('DELETE FROM customers WHERE id = ? RETURNING email', [$id]);
        $keys = ['customer:' . $id];
        if (is_array($row)) {
            $keys[] = 'customerByEmail:' . (string) $row['email'];
        }
        $this->mutated($keys);
    }

    /**
     * Explicit-id creation, as imports and migrations perform. A negative entry
     * may already exist for this id: unlike sequence-generated ids, explicit
     * ids are knowable — and therefore cacheable — before creation.
     */
    public function createCustomerWithId(int $id, string $email, string $name): void
    {
        $this->db->execute('INSERT INTO customers (id, email, name) OVERRIDING SYSTEM VALUE VALUES (?, ?, ?)', [$id, $email, $name]);
        $this->mutated(['customerByEmail:' . $email, 'customer:' . $id]);
    }

    public function createProduct(string $sku, string $name, int $categoryId, int $priceMinor): int
    {
        $id = (int) $this->db->fetchValue('INSERT INTO products (category_id, sku, name, price_minor, active) VALUES (?, ?, ?, ?, TRUE) RETURNING id', [$categoryId, $sku, $name, $priceMinor]);
        $this->mutated(['activeProducts:list', 'activeProducts:count', 'canPurchase:' . $sku]);
        return $id;
    }

    public function deactivateProduct(int $id, string $sku): void
    {
        $this->db->execute('UPDATE products SET active = FALSE WHERE id = ?', [$id]);
        $this->mutated(['activeProducts:list', 'activeProducts:count', 'canPurchase:' . $sku]);
    }

    // ---- transaction-boundary wiring ---------------------------------------

    public function commit(): void
    {
        // Nothing deferred: invalidations are immediate. The commit hook exists
        // so the wiring is explicit and symmetric with rollback().
    }

    /** @return int entries discarded by the rollback safety disposal */
    public function rollback(): int
    {
        // Rollback disposal is the defining cost of transaction awareness: only
        // the transaction-aware policy pays it. Other policies keep entries
        // that may reflect abandoned transactional state — exactly the failure
        // the experiment measures.
        if ($this->policy !== CachePolicy::TransactionAware) {
            return 0;
        }
        return $this->cache->discardAll();
    }

    // ---- internals ----------------------------------------------------------

    /**
     * @template T
     * @param callable():T $loader
     * @return T
     */
    private function cached(string $key, string $stability, callable $loader): mixed
    {
        if ($this->policy === CachePolicy::None) {
            return $loader();
        }
        if ($this->policy === CachePolicy::StableOnly && $stability !== 'stable') {
            return $loader();
        }
        $hit = $this->cache->lookup($key);
        if ($hit['found']) {
            /** @var T $cachedValue */
            $cachedValue = $hit['value'];
            return $cachedValue;
        }
        $value = $loader();
        $this->cache->put($key, $value);
        return $value;
    }

    /** @param list<string> $affectedKeys */
    private function mutated(array $affectedKeys): void
    {
        foreach ($affectedKeys as $key) {
            $this->cache->markAffected($key);
        }
        match ($this->policy) {
            CachePolicy::None, CachePolicy::NoInvalidation, CachePolicy::StableOnly => null,
            CachePolicy::Targeted => $this->invalidateNow($affectedKeys),
            CachePolicy::Coarse => $this->cache->flushNamespace(),
            CachePolicy::TransactionAware => $this->invalidateNow($affectedKeys),
        };
    }

    /** @param list<string> $keys */
    private function invalidateNow(array $keys): void
    {
        foreach ($keys as $key) {
            $this->cache->invalidate($key, true);
        }
    }

}
