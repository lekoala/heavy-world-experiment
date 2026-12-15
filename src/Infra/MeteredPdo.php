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
    public function __construct(
        string $dsn,
        ?string $username,
        ?string $password,
        ?array $options,
        private readonly SqlMetrics $metrics,
    ) {
        parent::__construct($dsn, $username, $password, $options);
    }

    public function beginTransaction(): bool
    {
        $result = parent::beginTransaction();
        if ($result) {
            $this->metrics->transactionStatement();
        }
        return $result;
    }

    public function commit(): bool
    {
        $result = parent::commit();
        if ($result) {
            $this->metrics->transactionStatement();
        }
        return $result;
    }

    public function rollBack(): bool
    {
        $result = parent::rollBack();
        if ($result) {
            $this->metrics->transactionStatement();
        }
        return $result;
    }

    public function exec(string $statement): int|false
    {
        $result = parent::exec($statement);
        if ($result !== false && preg_match('/^\s*(savepoint|release\s+savepoint|rollback\s+to\s+savepoint)\b/i', $statement) === 1) {
            $this->metrics->transactionStatement();
        }
        return $result;
    }
}
