<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Table;

#[Entity]
#[Table(name: 'stock_movements')]
class StockMovement
{
    #[Id, Column, GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    #[Column(name: 'product_id')]
    public int $productId;

    #[Column(name: 'warehouse_id')]
    public int $warehouseId;

    #[Column(name: 'quantity_delta')]
    public int $quantityDelta;

    #[Column]
    public string $reason;

    #[Column]
    public string $reference;

    #[Column(name: 'created_at')]
    public DateTimeImmutable $createdAt;

    public function __construct(int $productId, int $warehouseId, int $quantityDelta, string $reason, string $reference, DateTimeImmutable $createdAt)
    {
        $this->productId = $productId;
        $this->warehouseId = $warehouseId;
        $this->quantityDelta = $quantityDelta;
        $this->reason = $reason;
        $this->reference = $reference;
        $this->createdAt = $createdAt;
    }
}
