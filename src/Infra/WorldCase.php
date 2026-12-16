<?php

declare(strict_types=1);

namespace HeavyWorld\Infra;

use HeavyWorld\Domain\CustomerRegistry;
use HeavyWorld\Domain\Inventory;
use HeavyWorld\Domain\OrderService;
use HeavyWorld\Domain\ProductCatalog;
use Kaly\Db\Database;

final class WorldCase
{
    public readonly Database $db;
    public readonly ProductCatalog $catalog;
    public readonly CustomerRegistry $customers;
    public readonly Inventory $inventory;
    public readonly OrderService $orders;

    private function __construct(
        public readonly SharedWorld $world,
    ) {
        $schema = $world->schema;
        $this->db = $schema->db;
        $boundary = new NestedTransactionBoundary($schema->transactions);
        $this->catalog = new ProductCatalog($schema->db, $boundary);
        $this->customers = new CustomerRegistry($schema->db, $boundary);
        $this->inventory = new Inventory($schema->db, $boundary);
        $this->orders = new OrderService($schema->db, $boundary, $this->inventory);
    }

    public static function open(SharedWorld $world): self
    {
        if ($world->strategy === 'a') {
            $world->schema->transactions->begin();
            try {
                $world->seed();
            } catch (\Throwable $error) {
                $world->schema->transactions->rollBack();
                throw $error;
            }
        } elseif ($world->strategy === 'c') {
            $world->schema->transactions->createSavepoint('hw_case');
        }
        $world->schema->metrics->phase = 'test';
        return new self($world);
    }

    public function close(): void
    {
        $this->world->schema->metrics->phase = 'setup';
        if ($this->world->strategy === 'a') {
            $this->world->schema->transactions->rollBack();
        } elseif ($this->world->strategy === 'c') {
            $this->world->schema->transactions->rollbackToSavepoint('hw_case');
            $this->world->schema->transactions->releaseSavepoint('hw_case');
        }
    }

    public function countTable(string $table): int
    {
        if (!preg_match('/^[a-z_]+$/', $table)) {
            throw new \RuntimeException('Invalid table name');
        }
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM ' . $table);
    }
}
