<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

/** Canonical read result shared by every representation variant. */
final class RepresentationCanonical
{
    /** @return array<string,mixed> */
    public static function emptyOrder(int $id, string $reference, string $status, int $totalMinor): array
    {
        return [
            '_id' => $id,
            'reference' => $reference,
            'status' => $status,
            'totalMinor' => $totalMinor,
            'lineCount' => 0,
            'quantityTotal' => 0,
            'paymentAttemptCount' => 0,
            'confirmedPaymentMinor' => 0,
            '_lines' => [],
            '_payments' => [],
        ];
    }

    /** @param array<string,mixed> $order */
    public static function addLine(array &$order, int $productId, int $warehouseId, int $quantity, int $unitPriceMinor, bool $retainDetail): void
    {
        $order['lineCount']++;
        $order['quantityTotal'] += $quantity;
        if ($retainDetail) {
            $lines = $order['_lines'];
            if (!is_array($lines)) {
                throw new \RuntimeException('Canonical line buffer is invalid');
            }
            $lines[] = [
                'productId' => $productId,
                'warehouseId' => $warehouseId,
                'quantity' => $quantity,
                'unitPriceMinor' => $unitPriceMinor,
                'lineTotalMinor' => $quantity * $unitPriceMinor,
            ];
            $order['_lines'] = $lines;
        }
    }

    /** @param array<string,mixed> $order */
    public static function addPayment(array &$order, int $amountMinor, string $status, bool $retainDetail): void
    {
        $order['paymentAttemptCount']++;
        if ($status === 'confirmed') {
            $order['confirmedPaymentMinor'] += $amountMinor;
        }
        if ($retainDetail) {
            $payments = $order['_payments'];
            if (!is_array($payments)) {
                throw new \RuntimeException('Canonical payment buffer is invalid');
            }
            $payments[] = [
                'amountMinor' => $amountMinor,
                'status' => $status,
            ];
            $order['_payments'] = $payments;
        }
    }

    /**
     * @param array<array-key,array<string,mixed>> $ordersById
     * @return array{orders:list<array<string,mixed>>}
     */
    public static function finish(array $ordersById, string $shape, string $view): array
    {
        ksort($ordersById);
        $orders = [];
        foreach ($ordersById as $order) {
            unset($order['_id']);
            $detailed = $view === 'detailed';
            if ($detailed && ($shape === 'collection' || $shape === 'multi-collection')) {
                $order['lines'] = $order['_lines'];
            }
            if ($detailed && $shape === 'multi-collection') {
                $order['payments'] = $order['_payments'];
            }
            unset($order['_lines'], $order['_payments']);
            $orders[] = $order;
        }
        return ['orders' => $orders];
    }

    /** @param array<string,mixed> $canonical */
    public static function digest(array $canonical): string
    {
        return hash('sha256', (string) json_encode($canonical));
    }
}
