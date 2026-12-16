<?php

declare(strict_types=1);

namespace HeavyWorld\Domain;

use Kaly\Db\Database;
use RuntimeException;

final readonly class Inventory
{
    public const string FIXED_TIME = '2026-01-01 00:00:00+00';

    public function __construct(
        private Database $db,
        private TransactionBoundary $transactions,
        private bool $nativeSqlAtomicity = false,
    ) {}

    public function createWarehouse(string $code, string $name): int
    {
        return $this->transactions->transactional('inventory.createWarehouse', function () use ($code, $name): int {
            return (int) $this->db->fetchValue(
                'INSERT INTO warehouses (code, name) VALUES (?, ?) RETURNING id',
                [$code, $name],
            );
        });
    }

    public function receiveStock(int $productId, int $warehouseId, int $quantity, string $reference): void
    {
        $this->transactions->transactional('inventory.receiveStock', function () use ($productId, $warehouseId, $quantity, $reference): void {
            if ($quantity <= 0) {
                throw new RuntimeException('Quantity must be positive');
            }
            if ($this->nativeSqlAtomicity) {
                $written = $this->db->execute(
                    'WITH upserted AS (
                         INSERT INTO stock_levels (product_id, warehouse_id, on_hand, reserved) VALUES (?, ?, ?, 0)
                         ON CONFLICT (product_id, warehouse_id) DO UPDATE SET on_hand = stock_levels.on_hand + EXCLUDED.on_hand
                         RETURNING product_id, warehouse_id
                     )
                     INSERT INTO stock_movements (product_id, warehouse_id, quantity_delta, reason, reference, created_at)
                     SELECT product_id, warehouse_id, ?, ?, ?, ? FROM upserted',
                    [$productId, $warehouseId, $quantity, $quantity, 'receive', $reference, self::FIXED_TIME],
                );
                if ($written !== 1) {
                    throw new RuntimeException('Stock reception did not write exactly one movement');
                }
                return;
            }
            $this->db->execute(
                'INSERT INTO stock_levels (product_id, warehouse_id, on_hand, reserved) VALUES (?, ?, ?, 0)
                 ON CONFLICT (product_id, warehouse_id) DO UPDATE SET on_hand = stock_levels.on_hand + EXCLUDED.on_hand',
                [$productId, $warehouseId, $quantity],
            );
            $this->movement($productId, $warehouseId, $quantity, 'receive', $reference);
        });
    }

    public function reserveStock(int $productId, int $warehouseId, int $quantity, string $reference): void
    {
        $this->transactions->transactional('inventory.reserveStock', function () use ($productId, $warehouseId, $quantity, $reference): void {
            if ($quantity <= 0) {
                throw new RuntimeException('Quantity must be positive');
            }
            if ($this->nativeSqlAtomicity) {
                $updated = $this->db->execute(
                    'WITH updated AS (
                         UPDATE stock_levels SET reserved = reserved + ?
                         WHERE product_id = ? AND warehouse_id = ? AND on_hand - reserved >= ?
                         RETURNING product_id, warehouse_id
                     )
                     INSERT INTO stock_movements (product_id, warehouse_id, quantity_delta, reason, reference, created_at)
                     SELECT product_id, warehouse_id, 0, ?, ?, ? FROM updated',
                    [$quantity, $productId, $warehouseId, $quantity, 'reserve', $reference, self::FIXED_TIME],
                );
            } else {
                $updated = $this->db->execute(
                    'UPDATE stock_levels SET reserved = reserved + ? WHERE product_id = ? AND warehouse_id = ? AND on_hand - reserved >= ?',
                    [$quantity, $productId, $warehouseId, $quantity],
                );
            }
            if ($updated !== 1) {
                throw new RuntimeException('Insufficient available stock');
            }
            if (!$this->nativeSqlAtomicity) {
                $this->movement($productId, $warehouseId, 0, 'reserve', $reference);
            }
        });
    }

    public function releaseStock(int $productId, int $warehouseId, int $quantity, string $reference): void
    {
        $this->transactions->transactional('inventory.releaseStock', function () use ($productId, $warehouseId, $quantity, $reference): void {
            if ($quantity <= 0) {
                throw new RuntimeException('Quantity must be positive');
            }
            if ($this->nativeSqlAtomicity) {
                $updated = $this->db->execute(
                    'WITH updated AS (
                         UPDATE stock_levels SET reserved = reserved - ?
                         WHERE product_id = ? AND warehouse_id = ? AND reserved >= ?
                         RETURNING product_id, warehouse_id
                     )
                     INSERT INTO stock_movements (product_id, warehouse_id, quantity_delta, reason, reference, created_at)
                     SELECT product_id, warehouse_id, 0, ?, ?, ? FROM updated',
                    [$quantity, $productId, $warehouseId, $quantity, 'release', $reference, self::FIXED_TIME],
                );
            } else {
                $updated = $this->db->execute(
                    'UPDATE stock_levels SET reserved = reserved - ? WHERE product_id = ? AND warehouse_id = ? AND reserved >= ?',
                    [$quantity, $productId, $warehouseId, $quantity],
                );
            }
            if ($updated !== 1) {
                throw new RuntimeException('Cannot release more than the reserved quantity');
            }
            if (!$this->nativeSqlAtomicity) {
                $this->movement($productId, $warehouseId, 0, 'release', $reference);
            }
        });
    }

    public function transferStock(int $productId, int $fromWarehouseId, int $toWarehouseId, int $quantity, string $reference): void
    {
        $this->transactions->transactional('inventory.transferStock', function () use ($productId, $fromWarehouseId, $toWarehouseId, $quantity, $reference): void {
            if ($fromWarehouseId === $toWarehouseId || $quantity <= 0) {
                throw new RuntimeException('Invalid transfer');
            }
            $updated = $this->db->execute(
                'UPDATE stock_levels SET on_hand = on_hand - ? WHERE product_id = ? AND warehouse_id = ? AND on_hand - reserved >= ?',
                [$quantity, $productId, $fromWarehouseId, $quantity],
            );
            if ($updated !== 1) {
                throw new RuntimeException('Insufficient available stock for transfer');
            }
            $this->db->execute(
                'INSERT INTO stock_levels (product_id, warehouse_id, on_hand, reserved) VALUES (?, ?, ?, 0)
                 ON CONFLICT (product_id, warehouse_id) DO UPDATE SET on_hand = stock_levels.on_hand + EXCLUDED.on_hand',
                [$productId, $toWarehouseId, $quantity],
            );
            $this->movement($productId, $fromWarehouseId, -$quantity, 'transfer-out', $reference);
            $this->movement($productId, $toWarehouseId, $quantity, 'transfer-in', $reference);
        });
    }

    public function available(int $productId, int $warehouseId): int
    {
        $row = $this->db->fetchOne(
            'SELECT on_hand, reserved FROM stock_levels WHERE product_id = ? AND warehouse_id = ?',
            [$productId, $warehouseId],
        );
        if ($row === null) {
            return 0;
        }
        return (int) $row['on_hand'] - (int) $row['reserved'];
    }

    public function movementCount(string $reference): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM stock_movements WHERE reference = ?', [$reference]);
    }

    private function movement(int $productId, int $warehouseId, int $delta, string $reason, string $reference): void
    {
        $this->db->execute(
            'INSERT INTO stock_movements (product_id, warehouse_id, quantity_delta, reason, reference, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$productId, $warehouseId, $delta, $reason, $reference, self::FIXED_TIME],
        );
    }
}
