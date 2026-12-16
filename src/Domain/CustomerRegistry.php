<?php

declare(strict_types=1);

namespace HeavyWorld\Domain;

use Kaly\Db\Database;
use RuntimeException;

final readonly class CustomerRegistry
{
    public function __construct(
        private Database $db,
        private TransactionBoundary $transactions,
    ) {}

    public function register(string $email, string $name): int
    {
        return $this->transactions->transactional('customers.register', function () use ($email, $name): int {
            return (int) $this->db->fetchValue(
                'INSERT INTO customers (email, name) VALUES (?, ?) RETURNING id',
                [$email, $name],
            );
        });
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->db->fetchAll('SELECT id, email, name FROM customers ORDER BY id');
    }

    public function idByEmail(string $email): int
    {
        $id = $this->db->fetchOne('SELECT id FROM customers WHERE email = ?', [$email]);
        if ($id === null) {
            throw new RuntimeException('Customer not found: ' . $email);
        }
        return (int) $id['id'];
    }
}
