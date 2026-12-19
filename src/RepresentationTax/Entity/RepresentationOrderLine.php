<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;

#[Entity]
#[Table(name: 'order_lines')]
class RepresentationOrderLine
{
    #[Id]
    #[GeneratedValue(strategy: 'IDENTITY')]
    #[Column]
    public ?int $id = null;

    #[ManyToOne(targetEntity: RepresentationOrder::class, inversedBy: 'lines')]
    #[JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false)]
    public RepresentationOrder $order;

    #[Column(name: 'product_id')]
    public int $productId = 0;

    #[Column(name: 'warehouse_id')]
    public int $warehouseId = 0;

    #[Column]
    public int $quantity = 0;

    #[Column(name: 'unit_price_minor')]
    public int $unitPriceMinor = 0;
}
