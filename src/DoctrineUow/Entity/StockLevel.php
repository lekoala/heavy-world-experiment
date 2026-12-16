<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Table;

#[Entity]
#[Table(name: 'stock_levels')]
class StockLevel
{
    #[Id, Column(name: 'product_id')]
    public int $productId;

    #[Id, Column(name: 'warehouse_id')]
    public int $warehouseId;

    #[Column(name: 'on_hand')]
    public int $onHand = 0;

    #[Column]
    public int $reserved = 0;

    public function __construct(int $productId, int $warehouseId, int $onHand)
    {
        $this->productId = $productId;
        $this->warehouseId = $warehouseId;
        $this->onHand = $onHand;
    }
}
