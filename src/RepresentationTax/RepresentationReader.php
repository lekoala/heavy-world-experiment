<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

use Doctrine\ORM\EntityManager;
use HeavyWorld\RepresentationTax\Entity\RepresentationOrder;
use HeavyWorld\RepresentationTax\Entity\RepresentationOrderLine;
use HeavyWorld\RepresentationTax\Entity\RepresentationPaymentAttempt;
use PDO;
use RuntimeException;

final class RepresentationReader
{
    /** @return array<string,mixed> */
    public static function readDirect(PDO $pdo, TransferMetrics $metrics, string $variant, string $shape, string $view): array
    {
        return match ($variant) {
            'r5-sql-join' => self::directJoin($pdo, $metrics, $shape, $view),
            'r6-sql-grouped' => self::directGrouped($pdo, $metrics, $shape, $view, false),
            'r7-postgres-json' => self::directJson($pdo, $metrics, $shape, $view),
            'r8-sql-minimal' => $view === 'summary'
                ? self::directMinimalSummary($pdo, $metrics, $shape)
                : self::directGrouped($pdo, $metrics, $shape, $view, true),
            default => throw new RuntimeException('Unknown direct representation variant: ' . $variant),
        };
    }

    /** @return array<string,mixed> */
    public static function readDoctrine(EntityManager $em, TransferMetrics $metrics, string $variant, string $shape, string $view): array
    {
        return match ($variant) {
            'r1-doctrine-lazy' => self::doctrineEntities($em, $shape, $view, false, false),
            'r2-doctrine-fetch-join' => self::doctrineEntities($em, $shape, $view, true, false),
            'r3-doctrine-grouped' => self::doctrineEntities($em, $shape, $view, false, true),
            'r4-doctrine-projection' => $view === 'summary'
                ? self::doctrineProjectionSummary($em, $metrics, $shape)
                : self::doctrineProjectionDetailed($em, $metrics, $shape),
            default => throw new RuntimeException('Unknown Doctrine representation variant: ' . $variant),
        };
    }

    /** @return iterable<array<array-key,mixed>> */
    private static function iterate(PDO $pdo, TransferMetrics $metrics, string $sql, array $params = []): iterable
    {
        $metrics->statement();
        $started = (float) hrtime(true);
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        $metrics->driverMs += ((float) hrtime(true) - $started) / 1e6;
        $columns = $statement->columnCount();
        while (true) {
            $fetchStarted = (float) hrtime(true);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            $metrics->driverMs += ((float) hrtime(true) - $fetchStarted) / 1e6;
            if ($row === false) {
                break;
            }
            if (!is_array($row)) {
                throw new RuntimeException('PDO returned a non-array row');
            }
            $metrics->row($row, $columns);
            yield $row;
        }
    }

    /** @return array<string,mixed> */
    private static function directJoin(PDO $pdo, TransferMetrics $metrics, string $shape, string $view): array
    {
        $paymentJoin = $shape === 'multi-collection'
            ? ' LEFT JOIN payment_attempts p ON p.order_id = o.id'
            : '';
        $paymentColumns = $shape === 'multi-collection'
            ? ', p.id AS payment_id, p.amount_minor, p.status AS payment_status'
            : '';
        $lineJoin = $shape === 'simple' ? '' : ' LEFT JOIN order_lines l ON l.order_id = o.id';
        $lineColumns = $shape === 'simple'
            ? ''
            : ', l.id AS line_id, l.product_id, l.warehouse_id, l.quantity, l.unit_price_minor';
        $rows = self::iterate($pdo, $metrics,
            'SELECT o.id AS order_id, o.reference, o.status, o.total_minor' . $lineColumns . $paymentColumns .
            ' FROM orders o' . $lineJoin . $paymentJoin . ' ORDER BY o.id' . ($shape === 'simple' ? '' : ', l.id') . ($shape === 'multi-collection' ? ', p.id' : ''));

        $detailed = $view === 'detailed';
        $orders = [];
        $seenLines = [];
        $seenPayments = [];
        foreach ($rows as $row) {
            $orderId = (int) $row['order_id'];
            if (!isset($orders[$orderId])) {
                $orders[$orderId] = RepresentationCanonical::emptyOrder($orderId, (string) $row['reference'], (string) $row['status'], (int) $row['total_minor']);
            }
            if ($shape !== 'simple' && $row['line_id'] !== null) {
                $lineKey = $orderId . ':' . $row['line_id'];
                if (!isset($seenLines[$lineKey])) {
                    $seenLines[$lineKey] = true;
                    RepresentationCanonical::addLine($orders[$orderId], (int) $row['product_id'], (int) $row['warehouse_id'], (int) $row['quantity'], (int) $row['unit_price_minor'], $detailed);
                }
            }
            if ($shape === 'multi-collection' && $row['payment_id'] !== null) {
                $paymentKey = $orderId . ':' . $row['payment_id'];
                if (!isset($seenPayments[$paymentKey])) {
                    $seenPayments[$paymentKey] = true;
                    RepresentationCanonical::addPayment($orders[$orderId], (int) $row['amount_minor'], (string) $row['payment_status'], $detailed);
                }
            }
        }
        return RepresentationCanonical::finish($orders, $shape, $view);
    }

    /** @return array<string,mixed> */
    private static function directGrouped(PDO $pdo, TransferMetrics $metrics, string $shape, string $view, bool $minimalColumns): array
    {
        $orderColumns = $minimalColumns ? 'id, reference, status, total_minor' : '*';
        $orderRows = self::iterate($pdo, $metrics, 'SELECT ' . $orderColumns . ' FROM orders ORDER BY id');
        $orders = [];
        $ids = [];
        foreach ($orderRows as $row) {
            $id = (int) $row['id'];
            $ids[] = $id;
            $orders[$id] = RepresentationCanonical::emptyOrder($id, (string) $row['reference'], (string) $row['status'], (int) $row['total_minor']);
        }
        if ($ids === []) {
            return RepresentationCanonical::finish([], $shape, $view);
        }
        $places = implode(',', array_fill(0, count($ids), '?'));
        $detailed = $view === 'detailed';
        if ($shape !== 'simple') {
            $lineColumns = $minimalColumns ? 'order_id, product_id, warehouse_id, quantity, unit_price_minor' : '*';
            $lines = self::iterate($pdo, $metrics, 'SELECT ' . $lineColumns . ' FROM order_lines WHERE order_id IN (' . $places . ') ORDER BY order_id, id', $ids);
            foreach ($lines as $line) {
                RepresentationCanonical::addLine($orders[(int) $line['order_id']], (int) $line['product_id'], (int) $line['warehouse_id'], (int) $line['quantity'], (int) $line['unit_price_minor'], $detailed);
            }
        }
        if ($shape === 'multi-collection') {
            $paymentColumns = $minimalColumns ? 'order_id, amount_minor, status' : '*';
            $payments = self::iterate($pdo, $metrics, 'SELECT ' . $paymentColumns . ' FROM payment_attempts WHERE order_id IN (' . $places . ') ORDER BY order_id, id', $ids);
            foreach ($payments as $payment) {
                RepresentationCanonical::addPayment($orders[(int) $payment['order_id']], (int) $payment['amount_minor'], (string) $payment['status'], $detailed);
            }
        }
        return RepresentationCanonical::finish($orders, $shape, $view);
    }

    /** @return array<string,mixed> */
    private static function directJson(PDO $pdo, TransferMetrics $metrics, string $shape, string $view): array
    {
        if ($view === 'summary') {
            $lineSelect = $shape === 'simple' ? '' : ", COALESCE(ls.line_summary, jsonb_build_object('lineCount', 0, 'quantityTotal', 0)) AS line_summary";
            $lineJoin = $shape === 'simple' ? '' : " LEFT JOIN (SELECT order_id, jsonb_build_object('lineCount', COUNT(*), 'quantityTotal', COALESCE(SUM(quantity), 0)) AS line_summary FROM order_lines GROUP BY order_id) ls ON ls.order_id = o.id";
            $paymentSelect = $shape === 'multi-collection'
                ? ", COALESCE(ps.payment_summary, jsonb_build_object('paymentAttemptCount', 0, 'confirmedPaymentMinor', 0)) AS payment_summary"
                : '';
            $paymentJoin = $shape === 'multi-collection'
                ? " LEFT JOIN (SELECT order_id, jsonb_build_object('paymentAttemptCount', COUNT(*), 'confirmedPaymentMinor', COALESCE(SUM(amount_minor) FILTER (WHERE status = 'confirmed'), 0)) AS payment_summary FROM payment_attempts GROUP BY order_id) ps ON ps.order_id = o.id"
                : '';
            $rows = self::iterate($pdo, $metrics, 'SELECT o.id, o.reference, o.status, o.total_minor' . $lineSelect . $paymentSelect . ' FROM orders o' . $lineJoin . $paymentJoin . ' ORDER BY o.id');
            $orders = [];
            foreach ($rows as $row) {
                $order = RepresentationCanonical::emptyOrder((int) $row['id'], (string) $row['reference'], (string) $row['status'], (int) $row['total_minor']);
                if ($shape !== 'simple') {
                    $metrics->jsonDocumentCount++;
                }
                $lineData = $shape === 'simple' ? ['lineCount' => 0, 'quantityTotal' => 0] : self::decodedArray(json_decode((string) $row['line_summary'], true));
                $order['lineCount'] = (int) $lineData['lineCount'];
                $order['quantityTotal'] = (int) $lineData['quantityTotal'];
                if ($shape === 'multi-collection') {
                    $metrics->jsonDocumentCount++;
                    $paymentData = self::decodedArray(json_decode((string) $row['payment_summary'], true));
                    $order['paymentAttemptCount'] = (int) $paymentData['paymentAttemptCount'];
                    $order['confirmedPaymentMinor'] = (int) $paymentData['confirmedPaymentMinor'];
                }
                $orders[(int) $row['id']] = $order;
            }
            return RepresentationCanonical::finish($orders, $shape, 'summary');
        }

        $lineSelect = $shape === 'simple' ? '' : ", COALESCE(ls.lines_json, '[]'::jsonb) AS lines_json";
        $lineJoin = $shape === 'simple' ? '' : " LEFT JOIN (SELECT order_id, jsonb_agg(jsonb_build_object('productId', product_id, 'warehouseId', warehouse_id, 'quantity', quantity, 'unitPriceMinor', unit_price_minor) ORDER BY id) AS lines_json FROM order_lines GROUP BY order_id) ls ON ls.order_id = o.id";
        $paymentSelect = $shape === 'multi-collection'
            ? ", COALESCE(ps.payments_json, '[]'::jsonb) AS payments_json"
            : '';
        $paymentJoin = $shape === 'multi-collection'
            ? " LEFT JOIN (SELECT order_id, jsonb_agg(jsonb_build_object('amountMinor', amount_minor, 'status', status) ORDER BY id) AS payments_json FROM payment_attempts GROUP BY order_id) ps ON ps.order_id = o.id"
            : '';
        $rows = self::iterate($pdo, $metrics, 'SELECT o.id, o.reference, o.status, o.total_minor' . $lineSelect . $paymentSelect . ' FROM orders o' . $lineJoin . $paymentJoin . ' ORDER BY o.id');
        $orders = [];
        foreach ($rows as $row) {
            $order = RepresentationCanonical::emptyOrder((int) $row['id'], (string) $row['reference'], (string) $row['status'], (int) $row['total_minor']);
            if ($shape !== 'simple') {
                $metrics->jsonDocumentCount++;
                foreach (self::decodedArray(json_decode((string) $row['lines_json'], true)) as $lineValue) {
                    $line = self::rowArray($lineValue);
                    RepresentationCanonical::addLine($order, (int) $line['productId'], (int) $line['warehouseId'], (int) $line['quantity'], (int) $line['unitPriceMinor'], true);
                }
            }
            if ($shape === 'multi-collection') {
                $metrics->jsonDocumentCount++;
                foreach (self::decodedArray(json_decode((string) $row['payments_json'], true)) as $paymentValue) {
                    $payment = self::rowArray($paymentValue);
                    RepresentationCanonical::addPayment($order, (int) $payment['amountMinor'], (string) $payment['status'], true);
                }
            }
            $orders[(int) $row['id']] = $order;
        }
        return RepresentationCanonical::finish($orders, $shape, 'detailed');
    }


    /** @return array<string,mixed> */
    private static function directMinimalSummary(PDO $pdo, TransferMetrics $metrics, string $shape): array
    {
        $lineSelect = $shape === 'simple' ? '' : ', COALESCE(ls.line_count, 0) AS line_count, COALESCE(ls.quantity_total, 0) AS quantity_total';
        $lineJoin = $shape === 'simple' ? '' : ' LEFT JOIN (SELECT order_id, COUNT(*) AS line_count, SUM(quantity) AS quantity_total FROM order_lines GROUP BY order_id) ls ON ls.order_id = o.id';
        $paymentSelect = $shape === 'multi-collection'
            ? ', COALESCE(ps.payment_attempt_count, 0) AS payment_attempt_count, COALESCE(ps.confirmed_payment_minor, 0) AS confirmed_payment_minor'
            : '';
        $paymentJoin = $shape === 'multi-collection'
            ? ' LEFT JOIN (SELECT order_id, COUNT(*) AS payment_attempt_count, SUM(amount_minor) FILTER (WHERE status = \'confirmed\') AS confirmed_payment_minor FROM payment_attempts GROUP BY order_id) ps ON ps.order_id = o.id'
            : '';
        $rows = self::iterate($pdo, $metrics, 'SELECT o.id, o.reference, o.status, o.total_minor' . $lineSelect . $paymentSelect . ' FROM orders o' . $lineJoin . $paymentJoin . ' ORDER BY o.id');
        $orders = [];
        foreach ($rows as $row) {
            $order = RepresentationCanonical::emptyOrder((int) $row['id'], (string) $row['reference'], (string) $row['status'], (int) $row['total_minor']);
            $order['lineCount'] = (int) ($row['line_count'] ?? 0);
            $order['quantityTotal'] = (int) ($row['quantity_total'] ?? 0);
            if ($shape === 'multi-collection') {
                $order['paymentAttemptCount'] = (int) $row['payment_attempt_count'];
                $order['confirmedPaymentMinor'] = (int) $row['confirmed_payment_minor'];
            }
            $orders[(int) $row['id']] = $order;
        }
        return RepresentationCanonical::finish($orders, $shape, 'summary');
    }


    /** @return array<string,mixed> */
    private static function doctrineEntities(EntityManager $em, string $shape, string $view, bool $fetchJoin, bool $grouped): array
    {
        if ($fetchJoin && $shape === 'collection') {
            $orders = self::orderEntities($em->createQuery('SELECT o, l FROM ' . RepresentationOrder::class . ' o LEFT JOIN o.lines l ORDER BY o.id, l.id')->getResult());
        } elseif ($fetchJoin && $shape === 'multi-collection') {
            $orders = self::orderEntities($em->createQuery('SELECT o, l, p FROM ' . RepresentationOrder::class . ' o LEFT JOIN o.lines l LEFT JOIN o.paymentAttempts p ORDER BY o.id, l.id, p.id')->getResult());
        } else {
            $orders = self::orderEntities($em->createQuery('SELECT o FROM ' . RepresentationOrder::class . ' o ORDER BY o.id')->getResult());
        }

        $lines = [];
        $payments = [];
        if ($grouped && $shape !== 'simple') {
            $lines = self::lineEntities($em->createQuery('SELECT l FROM ' . RepresentationOrderLine::class . ' l WHERE l.order IN (:orders) ORDER BY l.id')
                ->setParameter('orders', $orders)->getResult());
        }
        if ($grouped && $shape === 'multi-collection') {
            $payments = self::paymentEntities($em->createQuery('SELECT p FROM ' . RepresentationPaymentAttempt::class . ' p WHERE p.order IN (:orders) ORDER BY p.id')
                ->setParameter('orders', $orders)->getResult());
        }

        $detailed = $view === 'detailed';
        $builders = [];
        foreach ($orders as $order) {
            $orderId = self::entityId($order);
            $builders[$orderId] = RepresentationCanonical::emptyOrder($orderId, $order->reference, $order->status, $order->totalMinor);
        }

        if ($grouped) {
            foreach ($lines as $line) {
                RepresentationCanonical::addLine($builders[self::entityId($line->order)], $line->productId, $line->warehouseId, $line->quantity, $line->unitPriceMinor, $detailed);
            }
            foreach ($payments as $payment) {
                RepresentationCanonical::addPayment($builders[self::entityId($payment->order)], $payment->amountMinor, $payment->status, $detailed);
            }
        } else {
            foreach ($orders as $order) {
                if ($shape !== 'simple') {
                    foreach ($order->lines as $line) {
                        RepresentationCanonical::addLine($builders[self::entityId($order)], $line->productId, $line->warehouseId, $line->quantity, $line->unitPriceMinor, $detailed);
                    }
                }
                if ($shape === 'multi-collection') {
                    foreach ($order->paymentAttempts as $payment) {
                        RepresentationCanonical::addPayment($builders[self::entityId($order)], $payment->amountMinor, $payment->status, $detailed);
                    }
                }
            }
        }
        return RepresentationCanonical::finish($builders, $shape, $view);
    }

    /** @return array<string,mixed> */
    private static function doctrineProjectionDetailed(EntityManager $em, TransferMetrics $metrics, string $shape): array
    {
        $select = 'o.id, o.reference, o.status, o.totalMinor';
        $joins = '';
        $orderBy = 'o.id';
        if ($shape !== 'simple') {
            $select .= ', l.id, l.productId, l.warehouseId, l.quantity, l.unitPriceMinor';
            $joins .= ' LEFT JOIN ' . RepresentationOrderLine::class . ' l WITH l.order = o';
            $orderBy .= ', l.id';
        }
        if ($shape === 'multi-collection') {
            $select .= ', p.id, p.amountMinor, p.status';
            $joins .= ' LEFT JOIN ' . RepresentationPaymentAttempt::class . ' p WITH p.order = o';
            $orderBy .= ', p.id';
        }
        $rows = self::detailedRows($em->createQuery('SELECT NEW ' . RepresentationDetailedRow::class . '(' . $select . ') FROM ' . RepresentationOrder::class . ' o' . $joins . ' ORDER BY ' . $orderBy)->toIterable());

        $orders = [];
        $seenLines = [];
        $seenPayments = [];
        foreach ($rows as $row) {
            $metrics->materializedObjectCount++;
            $orderId = $row->orderId;
            if (!isset($orders[$orderId])) {
                $orders[$orderId] = RepresentationCanonical::emptyOrder($orderId, $row->reference, $row->status, $row->totalMinor);
            }
            if ($shape !== 'simple' && $row->lineId !== null) {
                $key = $orderId . ':' . $row->lineId;
                if (!isset($seenLines[$key])) {
                    $seenLines[$key] = true;
                    RepresentationCanonical::addLine($orders[$orderId], self::requireInt($row->productId), self::requireInt($row->warehouseId), self::requireInt($row->quantity), self::requireInt($row->unitPriceMinor), true);
                }
            }
            if ($shape === 'multi-collection' && $row->paymentId !== null) {
                $key = $orderId . ':' . $row->paymentId;
                if (!isset($seenPayments[$key])) {
                    $seenPayments[$key] = true;
                    RepresentationCanonical::addPayment($orders[$orderId], self::requireInt($row->amountMinor), self::requireString($row->paymentStatus), true);
                }
            }
        }
        return RepresentationCanonical::finish($orders, $shape, 'detailed');
    }

    /** @return array<string,mixed> */
    private static function doctrineProjectionSummary(EntityManager $em, TransferMetrics $metrics, string $shape): array
    {
        if ($shape === 'simple') {
            $rows = self::summaryRows($em->createQuery('SELECT NEW ' . RepresentationSummaryRow::class . '(o.id, o.reference, o.status, o.totalMinor) FROM ' . RepresentationOrder::class . ' o ORDER BY o.id')->getResult());
        } else {
            $rows = self::summaryRows($em->createQuery('SELECT NEW ' . RepresentationSummaryRow::class . '(o.id, o.reference, o.status, o.totalMinor, COUNT(l.id), COALESCE(SUM(l.quantity), 0)) FROM ' . RepresentationOrder::class . ' o LEFT JOIN o.lines l GROUP BY o.id, o.reference, o.status, o.totalMinor ORDER BY o.id')->getResult());
        }
        $metrics->materializedObjectCount += count($rows);

        $paymentAggregates = [];
        if ($shape === 'multi-collection') {
            $paymentRows = self::paymentAggregateRows($em->createQuery('SELECT NEW ' . RepresentationPaymentAggregateRow::class . '(o.id, COUNT(p.id), COALESCE(SUM(CASE WHEN p.status = \'confirmed\' THEN p.amountMinor ELSE 0 END), 0)) FROM ' . RepresentationOrder::class . ' o LEFT JOIN o.paymentAttempts p GROUP BY o.id')->getResult());
            $metrics->materializedObjectCount += count($paymentRows);
            foreach ($paymentRows as $row) {
                $paymentAggregates[$row->orderId] = $row;
            }
        }

        $orders = [];
        foreach ($rows as $row) {
            $order = RepresentationCanonical::emptyOrder($row->orderId, $row->reference, $row->status, $row->totalMinor);
            $order['lineCount'] = $row->lineCount;
            $order['quantityTotal'] = $row->quantityTotal;
            $paymentAggregate = $paymentAggregates[$row->orderId] ?? null;
            $order['paymentAttemptCount'] = $paymentAggregate?->paymentAttemptCount ?? 0;
            $order['confirmedPaymentMinor'] = $paymentAggregate?->confirmedPaymentMinor ?? 0;
            $orders[$row->orderId] = $order;
        }
        return RepresentationCanonical::finish($orders, $shape, 'summary');
    }

    /** @return iterable<RepresentationDetailedRow> */
    private static function detailedRows(mixed $result): iterable
    {
        if (!is_iterable($result)) {
            throw new RuntimeException('Doctrine detailed projection did not return rows');
        }
        foreach ($result as $row) {
            if (!$row instanceof RepresentationDetailedRow) {
                throw new RuntimeException('Doctrine detailed projection returned an unexpected value');
            }
            yield $row;
        }
    }

    /** @return list<RepresentationSummaryRow> */
    private static function summaryRows(mixed $result): array
    {
        if (!is_array($result)) {
            throw new RuntimeException('Doctrine summary projection did not return rows');
        }
        $rows = [];
        foreach ($result as $row) {
            if (!$row instanceof RepresentationSummaryRow) {
                throw new RuntimeException('Doctrine summary projection returned an unexpected value');
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return list<RepresentationPaymentAggregateRow> */
    private static function paymentAggregateRows(mixed $result): array
    {
        if (!is_array($result)) {
            throw new RuntimeException('Doctrine payment projection did not return rows');
        }
        $rows = [];
        foreach ($result as $row) {
            if (!$row instanceof RepresentationPaymentAggregateRow) {
                throw new RuntimeException('Doctrine payment projection returned an unexpected value');
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private static function requireInt(?int $value): int
    {
        if ($value === null) {
            throw new RuntimeException('Expected non-null integer');
        }
        return $value;
    }

    private static function stringValue(mixed $value): string
    {
        if (!is_string($value)) {
            throw new RuntimeException('Expected string value');
        }
        return $value;
    }

    private static function requireString(?string $value): string
    {
        if ($value === null) {
            throw new RuntimeException('Expected non-null string');
        }
        return $value;
    }

    private static function entityId(RepresentationOrder $order): int
    {
        if ($order->id === null) {
            throw new RuntimeException('Hydrated order has no identifier');
        }
        return $order->id;
    }

    /** @return array<array-key,mixed> */
    private static function decodedArray(mixed $value): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('JSON value is not an array');
        }
        return $value;
    }

    /** @return array<array-key,mixed> */
    private static function rowArray(mixed $value): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('JSON row is not an array');
        }
        return $value;
    }

    /** @return list<RepresentationOrder> */
    private static function orderEntities(mixed $result): array
    {
        if (!is_array($result)) {
            throw new RuntimeException('Doctrine order query did not return a list');
        }
        $orders = [];
        foreach ($result as $order) {
            if (!$order instanceof RepresentationOrder) {
                throw new RuntimeException('Doctrine order query returned an unexpected value');
            }
            $orders[] = $order;
        }
        return $orders;
    }

    /** @return list<RepresentationOrderLine> */
    private static function lineEntities(mixed $result): array
    {
        if (!is_array($result)) {
            throw new RuntimeException('Doctrine line query did not return a list');
        }
        $lines = [];
        foreach ($result as $line) {
            if (!$line instanceof RepresentationOrderLine) {
                throw new RuntimeException('Doctrine line query returned an unexpected value');
            }
            $lines[] = $line;
        }
        return $lines;
    }

    /** @return list<RepresentationPaymentAttempt> */
    private static function paymentEntities(mixed $result): array
    {
        if (!is_array($result)) {
            throw new RuntimeException('Doctrine payment query did not return a list');
        }
        $payments = [];
        foreach ($result as $payment) {
            if (!$payment instanceof RepresentationPaymentAttempt) {
                throw new RuntimeException('Doctrine payment query returned an unexpected value');
            }
            $payments[] = $payment;
        }
        return $payments;
    }


}
