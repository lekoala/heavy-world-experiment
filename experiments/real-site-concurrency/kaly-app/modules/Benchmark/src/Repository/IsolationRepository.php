<?php

declare(strict_types=1);

namespace KalyBenchmark\Repository;

use KalyBenchmark\Database\BenchmarkDatabase;
use RuntimeException;

final readonly class IsolationRepository
{
    public function __construct(
        private BenchmarkDatabase $db,
    ) {}

    /** @return array{firstBackendPid:int,secondBackendPid:int} */
    public function transactionBackendProbe(): array
    {
        return $this->db->transactional(static function (BenchmarkDatabase $tx): array {
            $first = $tx->fetchOne('SELECT pg_backend_pid() AS pid');
            $second = $tx->fetchOne('SELECT pg_backend_pid() AS pid');
            $firstPid = (int) ($first['pid'] ?? 0);
            $secondPid = (int) ($second['pid'] ?? 0);
            if ($firstPid <= 0 || $firstPid !== $secondPid) {
                throw new RuntimeException('transaction backend handle changed during probe');
            }
            return ['firstBackendPid' => $firstPid, 'secondBackendPid' => $secondPid];
        });
    }
}
