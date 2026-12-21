<?php

declare(strict_types=1);

namespace KalyBenchmark\Database;

use Closure;
use PDO;
use Throwable;

final class PdoBenchmarkDatabase implements BenchmarkDatabase
{
    private PDO|Closure $pdo;

    public function __construct(PDO|Closure $pdo)
    {
        $this->pdo = $pdo;
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);
        return $statement->rowCount();
    }

    private function pdo(): PDO
    {
        if (!$this->pdo instanceof PDO) {
            $factory = $this->pdo;
            $this->pdo = $factory();
        }
        return $this->pdo;
    }

    public function transactional(callable $callback): mixed
    {
        if ($this->pdo()->inTransaction()) {
            throw new \LogicException('nested transactions are not supported by this adapter');
        }
        $this->pdo()->beginTransaction();
        try {
            $result = $callback(new self($this->pdo()));
            $this->pdo()->commit();
            return $result;
        } catch (Throwable $failure) {
            if ($this->pdo()->inTransaction()) {
                $this->pdo()->rollBack();
            }
            throw $failure;
        }
    }
}
