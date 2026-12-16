<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Table;

#[Entity]
#[Table(name: 'customers')]
class Customer
{
    #[Id, Column, GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    #[Column]
    public string $email;

    #[Column]
    public string $name;

    public function __construct(string $email, string $name)
    {
        $this->email = $email;
        $this->name = $name;
    }
}
