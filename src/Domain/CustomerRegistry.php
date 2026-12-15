<?php

declare(strict_types=1);

namespace HeavyWorld\Domain;

use Kaly\Db\TransactionManager;
use Kaly\Db\Database;
use RuntimeException;

final readonly class CustomerRegistry
{
    public function __construct(
        private Database $db,
        private TransactionManager $transactions,
    ) {}

    public function register(string $email, string $name): int
    {
        return $this->transactions->transactional(function () use ($email, $name): int {
            return (int) $this->db->fetchValue(
                'INSERT INTO customers (email, name) VALUES (?, ?) RETURNING id',
                [$email, $name],
            );
        });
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
