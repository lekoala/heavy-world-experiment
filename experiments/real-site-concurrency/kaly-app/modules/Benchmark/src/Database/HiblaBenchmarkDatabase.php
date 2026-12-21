<?php

declare(strict_types=1);

namespace KalyBenchmark\Database;

use Hibla\Postgres\PostgresClient;

use function Hibla\await;

final class HiblaBenchmarkDatabase implements BenchmarkDatabase
{
    public function __construct(
        private readonly mixed $db,
    ) {}

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = await($this->db->fetchOne($sql, $params));
        return is_array($row) ? $row : null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $result = await($this->db->query($sql, $params));
        return array_values($result->fetchAll());
    }

    public function execute(string $sql, array $params = []): int
    {
        return (int) await($this->db->execute($sql, $params));
    }

    public function transactional(callable $callback): mixed
    {
        if (!$this->db instanceof PostgresClient) {
            throw new \LogicException('nested transactions are not supported by this adapter');
        }
        return await($this->db->transaction(static function (mixed $transaction) use ($callback): mixed {
            return $callback(new self($transaction));
        }));
    }
}
