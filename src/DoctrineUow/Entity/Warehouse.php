<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Table;

#[Entity]
#[Table(name: 'warehouses')]
class Warehouse
{
    #[Id, Column, GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    #[Column]
    public string $code;

    #[Column]
    public string $name;

    public function __construct(string $code, string $name)
    {
        $this->code = $code;
        $this->name = $name;
    }
}
