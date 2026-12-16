<?php

declare(strict_types=1);

namespace HeavyWorld\Domain;

interface TransactionBoundary
{
    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function transactional(string $operationName, callable $operation): mixed;

    public function depth(): int;
}
