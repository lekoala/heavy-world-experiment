<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Table;

#[Entity]
#[Table(name: 'order_lines')]
class OrderLine
{
    #[Id, Column, GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    #[ManyToOne(targetEntity: Order::class)]
    #[JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false)]
    public Order $order;

    #[Column(name: 'product_id')]
    public int $productId;

    #[Column(name: 'warehouse_id')]
    public int $warehouseId;

    #[Column]
    public int $quantity;

    #[Column(name: 'unit_price_minor')]
    public int $unitPriceMinor;

    public function __construct(Order $order, int $productId, int $warehouseId, int $quantity, int $unitPriceMinor)
    {
        $this->order = $order;
        $this->productId = $productId;
        $this->warehouseId = $warehouseId;
        $this->quantity = $quantity;
        $this->unitPriceMinor = $unitPriceMinor;
    }
}
