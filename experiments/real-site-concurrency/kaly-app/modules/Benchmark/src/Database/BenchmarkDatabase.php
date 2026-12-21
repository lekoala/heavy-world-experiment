<?php

declare(strict_types=1);

namespace KalyBenchmark\Database;

interface BenchmarkDatabase
{
    /** @param array<int,mixed> $params @return array<string,mixed>|null */
    public function fetchOne(string $sql, array $params = []): ?array;

    /** @param array<int,mixed> $params @return list<array<string,mixed>> */
    public function fetchAll(string $sql, array $params = []): array;

    /** @param array<int,mixed> $params */
    public function execute(string $sql, array $params = []): int;

    /**
     * @template T
     * @param callable(BenchmarkDatabase): T $callback
     * @return T
     */
    public function transactional(callable $callback): mixed;
}
