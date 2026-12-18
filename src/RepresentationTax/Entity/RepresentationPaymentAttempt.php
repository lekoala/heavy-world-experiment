<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;

#[Entity]
#[Table(name: 'payment_attempts')]
class RepresentationPaymentAttempt
{
    #[Id]
    #[GeneratedValue(strategy: 'IDENTITY')]
    #[Column]
    public ?int $id = null;

    #[ManyToOne(targetEntity: RepresentationOrder::class, inversedBy: 'paymentAttempts')]
    #[JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false)]
    public RepresentationOrder $order;

    #[Column(name: 'amount_minor')]
    public int $amountMinor = 0;

    #[Column]
    public string $status = '';

    #[Column(name: 'created_at')]
    public ?DateTimeImmutable $createdAt = null;
}
