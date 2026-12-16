<?php

declare(strict_types=1);

namespace HeavyWorld\QueryPlans;

use Kaly\Db\Database;

/**
 * The application read paths inspected by the query-plan experiment. The SQL
 * constants are the single source of truth: execution and plan inspection use
 * the same statements, so no separate copy of the SQL is maintained for plan
 * tests.
 */
final readonly class CustomerOrderQueries
{
    /**
     * Paginated customer order history: selective equality predicates,
     * descending creation ordering and a bounded result limit.
     */
    public const string HISTORY_SQL = 'SELECT id, reference, status, total_minor, created_at FROM orders WHERE customer_id = ? AND status = ? ORDER BY created_at DESC LIMIT 20';

    /**
     * Per-status aggregate for one customer: no ordering, no limit — the whole
     * matching fraction must be read.
     */
    public const string STATUS_AGGREGATE_SQL = 'SELECT status, COUNT(*) AS n, SUM(total_minor) AS total_minor_sum FROM orders WHERE customer_id = ? GROUP BY status';

    public function __construct(private Database $db) {}

    /** @return list<array<string,mixed>> */
    public function history(int $customerId, string $status): array
    {
        return $this->db->fetchAll(self::HISTORY_SQL, [$customerId, $status]);
    }

    /** @return list<array<string,mixed>> */
    public function statusAggregate(int $customerId): array
    {
        return $this->db->fetchAll(self::STATUS_AGGREGATE_SQL, [$customerId]);
    }
}
