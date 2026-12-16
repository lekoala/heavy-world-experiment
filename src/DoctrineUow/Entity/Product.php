<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Table;

#[Entity]
#[Table(name: 'products')]
class Product
{
    #[Id, Column, GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    #[Column(name: 'category_id')]
    public int $categoryId;

    #[Column]
    public string $sku;

    #[Column]
    public string $name;

    #[Column(name: 'price_minor')]
    public int $priceMinor;

    #[Column]
    public bool $active = true;

    public function __construct(int $categoryId, string $sku, string $name, int $priceMinor)
    {
        $this->categoryId = $categoryId;
        $this->sku = $sku;
        $this->name = $name;
        $this->priceMinor = $priceMinor;
    }
}
