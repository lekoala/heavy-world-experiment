<?php

declare(strict_types=1);

namespace HeavyWorld\Fixtures;

use HeavyWorld\Domain\CustomerRegistry;
use HeavyWorld\Domain\Inventory;
use HeavyWorld\Domain\OrderService;
use HeavyWorld\Domain\ProductCatalog;

final readonly class WorldSeeder
{
    public function __construct(
        private ProductCatalog $catalog,
        private CustomerRegistry $customers,
        private Inventory $inventory,
        private OrderService $orders,
    ) {}

    /** Build a deterministic reference world through actual application services. */
    public function seed(WorldProfile $profile): void
    {
        $categoryIds = [];
        for ($i = 0; $i < $profile->categories; $i++) {
            $categoryIds[] = $this->catalog->createCategory(
                sprintf('cat-%04d', $i),
                sprintf('Category %04d', $i),
            );
        }

        $productIds = [];
        for ($i = 0; $i < $profile->products; $i++) {
            $productIds[] = $this->catalog->createProduct(
                sprintf('sku-%05d', $i),
                sprintf('Product %05d', $i),
                $categoryIds[$i % count($categoryIds)],
                500 + (($i * 37) % 9000),
            );
        }

        $warehouseIds = [];
        for ($i = 0; $i < $profile->warehouses; $i++) {
            $warehouseIds[] = $this->inventory->createWarehouse(
                sprintf('wh-%02d', $i),
                sprintf('Warehouse %02d', $i),
            );
        }

        foreach ($productIds as $productIndex => $productId) {
            foreach ($warehouseIds as $warehouseIndex => $warehouseId) {
                $this->inventory->receiveStock(
                    $productId,
                    $warehouseId,
                    1000 + (($productIndex + $warehouseIndex) % 25),
                    sprintf('seed-stock-%05d-%02d', $productIndex, $warehouseIndex),
                );
            }
        }

        $customerIds = [];
        for ($i = 0; $i < $profile->customers; $i++) {
            $customerIds[] = $this->customers->register(
                sprintf('customer-%05d@example.test', $i),
                sprintf('Customer %05d', $i),
            );
        }

        for ($i = 0; $i < $profile->orders; $i++) {
            $lines = [];
            for ($line = 0; $line < $profile->linesPerOrder; $line++) {
                $lines[] = [
                    'productId' => $productIds[($i * $profile->linesPerOrder + $line) % count($productIds)],
                    'warehouseId' => $warehouseIds[($i + $line) % count($warehouseIds)],
                    'quantity' => 1 + (($i + $line) % 3),
                ];
            }
            $this->orders->placeOrder(
                sprintf('hw-order-%06d', $i),
                $customerIds[$i % count($customerIds)],
                $lines,
            );
        }
    }
}
