<?php

declare(strict_types=1);

namespace HeavyWorld\TransactionCost;

use HeavyWorld\Domain\TransactionBoundary;
use HeavyWorld\Infra\NestedTransactionBoundary;
use Kaly\Db\TransactionManager;

/** T2 behavior: nested participants join the enclosing transaction without savepoints. */
final readonly class ParticipatingTransactionBoundary implements TransactionBoundary
{
    private NestedTransactionBoundary $topLevel;

    public function __construct(
        private TransactionManager $transactions,
        private ?TransactionTaxRecorder $recorder = null,
    ) {
        $this->topLevel = new NestedTransactionBoundary($transactions, $recorder);
    }

    public function transactional(string $operationName, callable $operation): mixed
    {
        if ($this->transactions->depth() > 0) {
            if ($this->recorder === null) {
                return $operation();
            }
            return $this->recorder->operation($operationName, $operation);
        }
        return $this->topLevel->transactional($operationName, $operation);
    }

    public function depth(): int
    {
        return $this->transactions->depth();
    }
}
