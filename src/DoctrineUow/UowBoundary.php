<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow;

use Doctrine\ORM\EntityManager;
use Throwable;

/**
 * D5 experimental boundary: finalizes the unit of work and closes the
 * EntityManager on any failure, without opening a SQL transaction around the
 * business code. Recovery requires a fresh EntityManager.
 */
final readonly class UowBoundary
{
    public function __construct(private EntityManager $em) {}

    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function execute(callable $operation): mixed
    {
        try {
            $result = $operation();
            $this->em->flush();
            return $result;
        } catch (Throwable $error) {
            $this->em->close();
            throw $error;
        }
    }
}
