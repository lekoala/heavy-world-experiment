<?php

declare(strict_types=1);

namespace HeavyWorld\ObservationTax;

use HeavyWorld\RepresentationTax\RepresentationCanonical;
use PDO;
use RuntimeException;

/**
 * Small probe reader reusing the Representation Tax canonical contract.
 * Workloads differ only in how they obtain the same detailed multi-collection
 * order result, which makes redundant queries and join multiplication visible
 * without changing business output. The SQL assembly and deduplication branches
 * intentionally stay close to the measured Representation Tax implementation.
 *
 * @mago-expect lint:kan-defect — the score follows the three workload shapes and canonical deduplication branches, not unrelated responsibilities.
 */
final class ObservedRepresentationReader
{
    /** @return array<string,mixed> */
    public static function read(PDO $pdo, string $workload, SqlObservationState $observation): array
    {
        return match ($workload) {
            'grouped-reference' => self::readGrouped($pdo, $observation),
            'repeated-queries' => self::readRepeated($pdo, $observation),
            'join-multiplied' => self::readJoinMultiplied($pdo, $observation),
            default => throw new RuntimeException('Unknown observation SQL workload: ' . $workload),
        };
    }

    /** @return array<string,mixed> */
    private static function readGrouped(PDO $pdo, SqlObservationState $observation): array
    {
        [$orders, $ids] = self::readOrderHeaders($pdo, $observation, 'orders.scan');
        if ($ids === []) {
            return RepresentationCanonical::finish([], 'multi-collection', 'detailed');
        }
        $places = implode(',', array_fill(0, count($ids), value: '?'));
        $lines = ObservedQueryIterator::rows(
            $pdo,
            $observation,
            'lines.byOrderIds',
            'SELECT order_id, product_id, warehouse_id, quantity, unit_price_minor FROM order_lines WHERE order_id IN (' . $places . ') ORDER BY order_id, id',
            $ids,
        );
        foreach ($lines as $line) {
            RepresentationCanonical::addLine(
                $orders[(int) $line['order_id']],
                (int) $line['product_id'],
                (int) $line['warehouse_id'],
                (int) $line['quantity'],
                (int) $line['unit_price_minor'],
                true,
            );
        }
        $payments = ObservedQueryIterator::rows(
            $pdo,
            $observation,
            'payments.byOrderIds',
            'SELECT order_id, amount_minor, status FROM payment_attempts WHERE order_id IN (' . $places . ') ORDER BY order_id, id',
            $ids,
        );
        foreach ($payments as $payment) {
            RepresentationCanonical::addPayment(
                $orders[(int) $payment['order_id']],
                (int) $payment['amount_minor'],
                (string) $payment['status'],
                true,
            );
        }
        return RepresentationCanonical::finish($orders, 'multi-collection', 'detailed');
    }

    /** @return array<string,mixed> */
    private static function readRepeated(PDO $pdo, SqlObservationState $observation): array
    {
        [$orders, $ids] = self::readOrderHeaders($pdo, $observation, 'orders.scan');
        foreach ($ids as $orderId) {
            $lines = ObservedQueryIterator::rows(
                $pdo,
                $observation,
                'lines.byOrderId',
                'SELECT order_id, product_id, warehouse_id, quantity, unit_price_minor FROM order_lines WHERE order_id = ? ORDER BY id',
                [$orderId],
            );
            foreach ($lines as $line) {
                RepresentationCanonical::addLine(
                    $orders[$orderId],
                    (int) $line['product_id'],
                    (int) $line['warehouse_id'],
                    (int) $line['quantity'],
                    (int) $line['unit_price_minor'],
                    true,
                );
            }
            $payments = ObservedQueryIterator::rows(
                $pdo,
                $observation,
                'payments.byOrderId',
                'SELECT order_id, amount_minor, status FROM payment_attempts WHERE order_id = ? ORDER BY id',
                [$orderId],
            );
            foreach ($payments as $payment) {
                RepresentationCanonical::addPayment(
                    $orders[$orderId],
                    (int) $payment['amount_minor'],
                    (string) $payment['status'],
                    true,
                );
            }
        }
        return RepresentationCanonical::finish($orders, 'multi-collection', 'detailed');
    }

    /** @return array<string,mixed> */
    private static function readJoinMultiplied(PDO $pdo, SqlObservationState $observation): array
    {
        $rows = ObservedQueryIterator::rows(
            $pdo,
            $observation,
            'orders.joinedLinesPayments',
            'SELECT o.id AS order_id, o.reference, o.status, o.total_minor,
                    l.id AS line_id, l.product_id, l.warehouse_id, l.quantity, l.unit_price_minor,
                    p.id AS payment_id, p.amount_minor, p.status AS payment_status
             FROM orders o
             LEFT JOIN order_lines l ON l.order_id = o.id
             LEFT JOIN payment_attempts p ON p.order_id = o.id
             ORDER BY o.id, l.id, p.id',
        );
        $orders = [];
        $seenLines = [];
        $seenPayments = [];
        foreach ($rows as $row) {
            $orderId = (int) $row['order_id'];
            if (!array_key_exists($orderId, $orders)) {
                $orders[$orderId] = RepresentationCanonical::emptyOrder(
                    $orderId,
                    (string) $row['reference'],
                    (string) $row['status'],
                    (int) $row['total_minor'],
                );
            }
            if ($row['line_id'] !== null) {
                $lineKey = $orderId . ':' . $row['line_id'];
                if (!array_key_exists($lineKey, $seenLines)) {
                    $seenLines[$lineKey] = true;
                    RepresentationCanonical::addLine(
                        $orders[$orderId],
                        (int) $row['product_id'],
                        (int) $row['warehouse_id'],
                        (int) $row['quantity'],
                        (int) $row['unit_price_minor'],
                        true,
                    );
                }
            }
            if ($row['payment_id'] !== null) {
                $paymentKey = $orderId . ':' . $row['payment_id'];
                if (!array_key_exists($paymentKey, $seenPayments)) {
                    $seenPayments[$paymentKey] = true;
                    RepresentationCanonical::addPayment(
                        $orders[$orderId],
                        (int) $row['amount_minor'],
                        (string) $row['payment_status'],
                        true,
                    );
                }
            }
        }
        return RepresentationCanonical::finish($orders, 'multi-collection', 'detailed');
    }

    /** @return array{array<int,array<string,mixed>>,list<int>} */
    private static function readOrderHeaders(PDO $pdo, SqlObservationState $observation, string $fingerprint): array
    {
        $orders = [];
        $ids = [];
        foreach (ObservedQueryIterator::rows($pdo, $observation, $fingerprint, 'SELECT id, reference, status, total_minor FROM orders ORDER BY id') as $row) {
            $id = (int) $row['id'];
            $ids[] = $id;
            $orders[$id] = RepresentationCanonical::emptyOrder($id, (string) $row['reference'], (string) $row['status'], (int) $row['total_minor']);
        }
        return [$orders, $ids];
    }

}
