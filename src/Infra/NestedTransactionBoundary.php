<?php

declare(strict_types=1);

namespace HeavyWorld\Infra;

use HeavyWorld\Domain\TransactionBoundary;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;
use Kaly\Db\TransactionManager;

/** T1 reference behavior: independent service transactions and nested savepoints. */
final readonly class NestedTransactionBoundary implements TransactionBoundary
{
    public function __construct(
        private TransactionManager $transactions,
        private ?TransactionTaxRecorder $recorder = null,
    ) {}

    public function transactional(string $operationName, callable $operation): mixed
    {
        $run = fn (): mixed => $this->transactions->transactional(static fn (): mixed => $operation());
        if ($this->recorder === null) {
            return $run();
        }
        return $this->recorder->operation($operationName, $run);
    }

    public function depth(): int
    {
        return $this->transactions->depth();
    }
}
