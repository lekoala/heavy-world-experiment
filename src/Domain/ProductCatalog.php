<?php

declare(strict_types=1);

namespace HeavyWorld\Domain;

use Kaly\Db\Database;
use RuntimeException;

final readonly class ProductCatalog
{
    public function __construct(
        private Database $db,
        private TransactionBoundary $transactions,
    ) {}

    public function createCategory(string $code, string $name): int
    {
        return $this->transactions->transactional('catalog.createCategory', function () use ($code, $name): int {
            return (int) $this->db->fetchValue(
                'INSERT INTO categories (code, name) VALUES (?, ?) RETURNING id',
                [$code, $name],
            );
        });
    }

    public function createProduct(string $sku, string $name, int $categoryId, int $priceMinor): int
    {
        return $this->transactions->transactional('catalog.createProduct', function () use ($sku, $name, $categoryId, $priceMinor): int {
            if ($priceMinor < 0) {
                throw new RuntimeException('Price cannot be negative');
            }
            return (int) $this->db->fetchValue(
                'INSERT INTO products (category_id, sku, name, price_minor, active) VALUES (?, ?, ?, ?, TRUE) RETURNING id',
                [$categoryId, $sku, $name, $priceMinor],
            );
        });
    }

    public function deactivateProduct(int $productId): void
    {
        $this->transactions->transactional('catalog.deactivateProduct', function () use ($productId): void {
            if ($this->db->execute('UPDATE products SET active = FALSE WHERE id = ?', [$productId]) !== 1) {
                throw new RuntimeException('Product not found');
            }
        });
    }

    /** @return array<string,mixed> */
    public function productBySku(string $sku): array
    {
        $row = $this->db->fetchOne('SELECT * FROM products WHERE sku = ?', [$sku]);
        if ($row === null) {
            throw new RuntimeException('Product not found: ' . $sku);
        }
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function activeProducts(int $limit = 20): array
    {
        return $this->db->fetchAll(
            'SELECT id, sku, name, price_minor FROM products WHERE active = TRUE ORDER BY id LIMIT ?',
            [$limit],
        );
    }
}
