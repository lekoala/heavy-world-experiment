<?php

declare(strict_types=1);

namespace HeavyWorld\TransactionCost;

use HeavyWorld\Domain\TransactionBoundary;
use Kaly\Db\TransactionManager;

/**
 * T3 behavior: operations proven to be one atomic SQL statement avoid explicit transaction control;
 * other operations retain T2 ownership rules.
 *
 * Laboratory-only construct: this whitelist is coupled by convention to the native-SQL
 * flag in Inventory. If an implementation gains statements without this list being
 * updated, atomicity is silently lost. Do not generalize this mechanism upstream.
 */
final readonly class NativeSqlTransactionBoundary implements TransactionBoundary
{
    /** @var list<string> */
    private const array SINGLE_STATEMENT_OPERATIONS = [
        'catalog.createCategory',
        'catalog.createProduct',
        'catalog.deactivateProduct',
        'customers.register',
        'inventory.createWarehouse',
        'inventory.receiveStock',
        'inventory.reserveStock',
        'inventory.releaseStock',
    ];

    private ParticipatingTransactionBoundary $participating;

    public function __construct(
        TransactionManager $transactions,
        private ?TransactionTaxRecorder $recorder = null,
    ) {
        $this->participating = new ParticipatingTransactionBoundary($transactions, $recorder);
    }

    public function transactional(string $operationName, callable $operation): mixed
    {
        if (in_array($operationName, self::SINGLE_STATEMENT_OPERATIONS, true)) {
            if ($this->recorder === null) {
                return $operation();
            }
            return $this->recorder->operation($operationName, $operation);
        }
        return $this->participating->transactional($operationName, $operation);
    }

    public function depth(): int
    {
        return $this->participating->depth();
    }
}
