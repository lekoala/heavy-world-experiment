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
#[Table(name: 'orders')]
class Order
{
    #[Id, Column, GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    #[Column]
    public string $reference;

    #[Column(name: 'customer_id')]
    public int $customerId;

    #[Column]
    public string $status = 'pending';

    #[Column(name: 'total_minor')]
    public int $totalMinor = 0;

    #[Column(name: 'created_at')]
    public DateTimeImmutable $createdAt;

    public function __construct(string $reference, int $customerId, DateTimeImmutable $createdAt)
    {
        $this->reference = $reference;
        $this->customerId = $customerId;
        $this->createdAt = $createdAt;
    }
}
