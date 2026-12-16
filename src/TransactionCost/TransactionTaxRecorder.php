<?php

declare(strict_types=1);

namespace HeavyWorld\TransactionCost;

use HeavyWorld\Infra\TransactionControlObserver;

final class TransactionTaxRecorder implements TransactionControlObserver
{
    /** @var array<string,int> */
    private array $categories = [];
    /** @var array<string,float> */
    private array $categoryMs = [];
    /** @var array<string,array<string,int|float>> */
    private array $origins = [];
    /** @var array<string,array<string,int|float>> */
    private array $operations = [];
    /** @var list<string> */
    private array $originStack = [];
    /** @var list<string> */
    private array $operationStack = [];
    private float $transactionControlMs = 0.0;
    private int $failedControlCount = 0;
    private ?float $transactionStartedAt = null;
    private float $explicitTransactionMs = 0.0;
    private int $explicitTransactionCount = 0;
    /** @var list<float> */
    private array $savepointStartedAt = [];
    private float $savepointScopeMs = 0.0;
    private int $savepointScopeCount = 0;

    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function withOrigin(string $origin, callable $operation): mixed
    {
        $this->originStack[] = $origin;
        try {
            return $operation();
        } finally {
            array_pop($this->originStack);
        }
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public function operation(string $operation, callable $callback): mixed
    {
        $this->operationStack[] = $operation;
        try {
            return $callback();
        } finally {
            array_pop($this->operationStack);
        }
    }

    public function recordTransactionControl(string $category, float $durationMs, bool $successful): void
    {
        $origin = $this->originStack === [] ? 'unscoped' : $this->originStack[array_key_last($this->originStack)];
        $operation = $this->operationStack === [] ? 'unscoped' : implode('>', $this->operationStack);

        $this->increment($this->categories, $category);
        $this->categoryMs[$category] = ($this->categoryMs[$category] ?? 0.0) + $durationMs;
        $this->incrementNested($this->origins, $origin, $category);
        $this->origins[$origin]['durationMs'] = ($this->origins[$origin]['durationMs'] ?? 0.0) + $durationMs;
        $this->incrementNested($this->operations, $operation, $category);
        $this->operations[$operation]['durationMs'] = ($this->operations[$operation]['durationMs'] ?? 0.0) + $durationMs;
        $this->transactionControlMs += $durationMs;
        if (!$successful) {
            $this->failedControlCount++;
        }

        $now = (float) hrtime(true);
        if ($category === 'BEGIN' && $successful) {
            $this->transactionStartedAt = $now;
        }
        if (($category === 'COMMIT' || $category === 'ROLLBACK') && $successful && $this->transactionStartedAt !== null) {
            $this->explicitTransactionMs += ($now - $this->transactionStartedAt) / 1e6;
            $this->explicitTransactionCount++;
            $this->transactionStartedAt = null;
        }
        if ($category === 'SAVEPOINT' && $successful) {
            $this->savepointStartedAt[] = $now;
        }
        if ($category === 'RELEASE SAVEPOINT' && $successful && $this->savepointStartedAt !== []) {
            $started = array_pop($this->savepointStartedAt);
            $this->savepointScopeMs += ($now - $started) / 1e6;
            $this->savepointScopeCount++;
        }
    }

    public function reset(): void
    {
        $this->categories = [];
        $this->categoryMs = [];
        $this->origins = [];
        $this->operations = [];
        $this->transactionControlMs = 0.0;
        $this->failedControlCount = 0;
        $this->explicitTransactionMs = 0.0;
        $this->explicitTransactionCount = 0;
        $this->transactionStartedAt = null;
        $this->savepointStartedAt = [];
        $this->savepointScopeMs = 0.0;
        $this->savepointScopeCount = 0;
    }

    /** @return array<string,mixed> */
    public function export(): array
    {
        return [
            'categories' => $this->categories,
            'categoryMs' => $this->roundMap($this->categoryMs),
            'origins' => $this->roundNested($this->origins),
            'operations' => $this->roundNested($this->operations),
            'transactionControlMs' => round($this->transactionControlMs, 3),
            'failedControlCount' => $this->failedControlCount,
            'explicitTransactionCount' => $this->explicitTransactionCount,
            'explicitTransactionMs' => round($this->explicitTransactionMs, 3),
            'savepointScopeCount' => $this->savepointScopeCount,
            'savepointScopeMs' => round($this->savepointScopeMs, 3),
        ];
    }

    /** @param array<string,int> $values */
    private function increment(array &$values, string $key): void
    {
        $values[$key] = ($values[$key] ?? 0) + 1;
    }

    /** @param array<string,array<string,int|float>> $values */
    private function incrementNested(array &$values, string $outer, string $inner): void
    {
        $values[$outer][$inner] = ($values[$outer][$inner] ?? 0) + 1;
    }

    /** @param array<string,float> $values @return array<string,float> */
    private function roundMap(array $values): array
    {
        return array_map(static fn (float $value): float => round($value, 3), $values);
    }

    /** @param array<string,array<string,int|float>> $values @return array<string,array<string,int|float>> */
    private function roundNested(array $values): array
    {
        foreach ($values as $key => $inner) {
            if (isset($inner['durationMs'])) {
                $values[$key]['durationMs'] = round((float) $inner['durationMs'], 3);
            }
        }
        return $values;
    }
}
