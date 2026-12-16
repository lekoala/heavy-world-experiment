<?php

declare(strict_types=1);

namespace HeavyWorld\Infra;

use PDO;

/**
 * Counts transaction control at the driver boundary. This is benchmark
 * instrumentation, not production transaction behavior.
 */
final class MeteredPdo extends PDO
{
    private ?TransactionControlObserver $transactionControlObserver = null;

    public function __construct(
        string $dsn,
        ?string $username,
        ?string $password,
        ?array $options,
        private readonly SqlMetrics $metrics,
    ) {
        parent::__construct($dsn, $username, $password, $options);
    }

    public function setTransactionControlObserver(?TransactionControlObserver $observer): void
    {
        $this->transactionControlObserver = $observer;
    }

    public function beginTransaction(): bool
    {
        $started = (float) hrtime(true);
        $successful = false;
        try {
            $result = parent::beginTransaction();
            $successful = $result;
            if ($result) {
                $this->metrics->transactionStatement();
            }
            return $result;
        } finally {
            $this->recordControl('BEGIN', $started, $successful);
        }
    }

    public function commit(): bool
    {
        $started = (float) hrtime(true);
        $successful = false;
        try {
            $result = parent::commit();
            $successful = $result;
            if ($result) {
                $this->metrics->transactionStatement();
            }
            return $result;
        } finally {
            $this->recordControl('COMMIT', $started, $successful);
        }
    }

    public function rollBack(): bool
    {
        $started = (float) hrtime(true);
        $successful = false;
        try {
            $result = parent::rollBack();
            $successful = $result;
            if ($result) {
                $this->metrics->transactionStatement();
            }
            return $result;
        } finally {
            $this->recordControl('ROLLBACK', $started, $successful);
        }
    }

    public function exec(string $statement): int|false
    {
        $category = self::transactionControlCategory($statement);
        if ($category === null) {
            return parent::exec($statement);
        }

        $started = (float) hrtime(true);
        $successful = false;
        try {
            $result = parent::exec($statement);
            $successful = $result !== false;
            if ($result !== false) {
                $this->metrics->transactionStatement();
            }
            return $result;
        } finally {
            $this->recordControl($category, $started, $successful);
        }
    }

    private function recordControl(string $category, float $started, bool $successful): void
    {
        $this->transactionControlObserver?->recordTransactionControl(
            $category,
            ((float) hrtime(true) - $started) / 1e6,
            $successful,
        );
    }

    private static function transactionControlCategory(string $statement): ?string
    {
        $normalized = strtoupper((string) preg_replace('/\s+/', ' ', trim($statement)));
        return match (true) {
            str_starts_with($normalized, 'SAVEPOINT') => 'SAVEPOINT',
            str_starts_with($normalized, 'RELEASE SAVEPOINT') => 'RELEASE SAVEPOINT',
            str_starts_with($normalized, 'ROLLBACK TO SAVEPOINT') => 'ROLLBACK TO SAVEPOINT',
            default => null,
        };
    }
}
