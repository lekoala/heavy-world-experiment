<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

use HeavyWorld\Domain\Inventory;
use Kaly\Db\Database;
use RuntimeException;

/**
 * Application-level write service for payment attempts. The reference payments
 * table intentionally keeps one payment per order, while this experiment needs
 * independent multi-collection cardinality.
 */
final readonly class PaymentAttemptService
{
    public function __construct(private Database $db) {}

    public function recordAttempt(int $orderId, int $amountMinor, string $status): int
    {
        if (!in_array($status, ['confirmed', 'failed'], true)) {
            throw new RuntimeException('Unknown payment attempt status: ' . $status);
        }
        $order = $this->db->fetchOne('SELECT id FROM orders WHERE id = ?', [$orderId]);
        if ($order === null) {
            throw new RuntimeException('Order not found');
        }
        return (int) $this->db->fetchValue(
            'INSERT INTO payment_attempts (order_id, amount_minor, status, created_at) VALUES (?, ?, ?, ?) RETURNING id',
            [$orderId, $amountMinor, $status, Inventory::FIXED_TIME],
        );
    }
}
