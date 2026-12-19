<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\Table;

#[Entity]
#[Table(name: 'orders')]
class RepresentationOrder
{
    #[Id]
    #[GeneratedValue(strategy: 'IDENTITY')]
    #[Column]
    public ?int $id = null;

    /** @var Collection<int,RepresentationOrderLine> */
    #[OneToMany(targetEntity: RepresentationOrderLine::class, mappedBy: 'order')]
    public Collection $lines;

    /** @var Collection<int,RepresentationPaymentAttempt> */
    #[OneToMany(targetEntity: RepresentationPaymentAttempt::class, mappedBy: 'order')]
    public Collection $paymentAttempts;

    #[Column]
    public string $reference = '';

    #[Column(name: 'customer_id', type: 'bigint')]
    public int $customerId = 0;

    #[Column]
    public string $status = '';

    #[Column(name: 'total_minor')]
    public int $totalMinor = 0;

    #[Column(name: 'created_at')]
    public ?DateTimeImmutable $createdAt = null;

    public function __construct()
    {
        $this->lines = new ArrayCollection();
        $this->paymentAttempts = new ArrayCollection();
    }
}
