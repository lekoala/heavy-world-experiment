<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

use Kaly\Db\Database;
use RuntimeException;

/**
 * Customer read gateway. Records every logical demand for a customer row;
 * when a ScopedMemoizer is present the underlying SQL execution happens at
 * most once per key inside the scope. The gateway itself has no opinion about
 * whether the demand is legitimate — that distinction belongs to the callers.
 */
final readonly class CustomerGateway
{
    public function __construct(
        private Database $db,
        private DemandRecorder $demand,
        private ?ScopedMemoizer $memoizer = null,
    ) {}

    /** @return array{id:int,email:string,name:string} */
    public function read(int $customerId): array
    {
        $this->demand->request('customer');
        $load = function () use ($customerId): array {
            $row = $this->db->fetchOne('SELECT id, email, name FROM customers WHERE id = ?', [$customerId]);
            if ($row === null) {
                throw new RuntimeException('Customer not found');
            }
            return ['id' => (int) $row['id'], 'email' => (string) $row['email'], 'name' => (string) $row['name']];
        };
        if ($this->memoizer !== null) {
            /** @var array{id:int,email:string,name:string} */
            return $this->memoizer->remember('customer:' . $customerId, $load);
        }
        return $load();
    }
}
