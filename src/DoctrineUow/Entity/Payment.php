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
#[Table(name: 'payments')]
class Payment
{
    #[Id, Column, GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    #[Column(name: 'order_id')]
    public int $orderId;

    #[Column(name: 'amount_minor')]
    public int $amountMinor;

    #[Column]
    public string $status;

    #[Column(name: 'created_at')]
    public DateTimeImmutable $createdAt;

    public function __construct(int $orderId, int $amountMinor, string $status, DateTimeImmutable $createdAt)
    {
        $this->orderId = $orderId;
        $this->amountMinor = $amountMinor;
        $this->status = $status;
        $this->createdAt = $createdAt;
    }
}
