<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use HeavyWorld\DoctrineUow\Entity\Order;
use HeavyWorld\DoctrineUow\Entity\OrderLine;
use HeavyWorld\DoctrineUow\Entity\Payment;
use HeavyWorld\DoctrineUow\Entity\Product;
use HeavyWorld\DoctrineUow\Entity\StockLevel;
use HeavyWorld\DoctrineUow\Entity\StockMovement;
use RuntimeException;

/**
 * Order workflow implemented through Doctrine for the unit-of-work experiment.
 * Variants differ only in transaction/flushing structure:
 *
 * - d1: pure unit of work, one final flush, no explicit transaction control;
 * - d2: everything inside EntityManager::wrapInTransaction();
 * - d3: nested transactional services (per-line wrapInTransaction inside the order wrap);
 * - d4: mixed immediate DBAL conditional stock writes plus flush inside one enclosing transaction;
 * - d5: UowBoundary — automatic flush and close-on-error without a SQL transaction;
 * - d6: negative control — mixed immediate writes without an enclosing transaction.
 *
 * Entities intentionally use plain foreign-key scalars except OrderLine::order,
 * which must be an association so the unit of work can resolve insert order and
 * the generated key. This experiment measures transaction structure, not
 * mapping ergonomics.
 */
final readonly class DoctrineShop
{
    public const array VARIANTS = ['d1', 'd2', 'd3', 'd4', 'd5', 'd6'];

    public function __construct(
        private EntityManager $em,
        private Connection $connection,
    ) {}

    private static function fixedTime(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-01 00:00:00+00:00');
    }

    /**
     * @param list<array{productId:int,warehouseId:int,quantity:int}> $lines
     */
    public function placeOrder(string $variant, string $reference, int $customerId, array $lines): int
    {
        return match ($variant) {
            'd1' => $this->placeOrderD1($reference, $customerId, $lines),
            'd2' => $this->placeOrderD2($reference, $customerId, $lines),
            'd3' => $this->placeOrderD3($reference, $customerId, $lines),
            'd4' => $this->placeOrderD4($reference, $customerId, $lines),
            'd5' => $this->placeOrderD5($reference, $customerId, $lines),
            'd6' => $this->placeOrderD6($reference, $customerId, $lines),
            default => throw new RuntimeException('Unknown doctrine variant: ' . $variant),
        };
    }

    /** @param list<array{productId:int,warehouseId:int,quantity:int}> $lines */
    private function placeOrderD1(string $reference, int $customerId, array $lines): int
    {
        $order = $this->buildOrder($reference, $customerId, $lines);
        $this->em->flush();
        return (int) $order->id;
    }

    /** @param list<array{productId:int,warehouseId:int,quantity:int}> $lines */
    private function placeOrderD2(string $reference, int $customerId, array $lines): int
    {
        $order = null;
        $this->em->wrapInTransaction(function () use ($reference, $customerId, $lines, &$order): void {
            // The generated key only exists after wrapInTransaction's automatic flush,
            // so the identity is read after the boundary completes.
            $order = $this->buildOrder($reference, $customerId, $lines);
        });
        if (!$order instanceof Order) {
            throw new RuntimeException('Order placement did not complete');
        }
        return (int) $order->id;
    }

    /** @param list<array{productId:int,warehouseId:int,quantity:int}> $lines */
    private function placeOrderD3(string $reference, int $customerId, array $lines): int
    {
        $placed = null;
        $this->em->wrapInTransaction(function () use ($reference, $customerId, $lines, &$placed): void {
            if ($lines === []) {
                throw new RuntimeException('An order requires at least one line');
            }
            $order = new Order($reference, $customerId, self::fixedTime());
            $this->em->persist($order);
            $total = 0;
            foreach ($lines as $line) {
                $product = $this->product($line['productId']);
                $this->reserveStockNestedService($line['productId'], $line['warehouseId'], $line['quantity'], $reference);
                $total += $product->priceMinor * $line['quantity'];
                $this->em->persist(new OrderLine($order, $line['productId'], $line['warehouseId'], $line['quantity'], $product->priceMinor));
            }
            $order->totalMinor = $total;
            $placed = $order;
        });
        if (!$placed instanceof Order) {
            throw new RuntimeException('Order placement did not complete');
        }
        return (int) $placed->id;
    }

    /**
     * Nested transactional service: realistic per-service wrapInTransaction.
     * Its automatic flush persists every pending unit-of-work change, not only
     * the reservation — an important structural finding of this variant.
     */
    private function reserveStockNestedService(int $productId, int $warehouseId, int $quantity, string $reference): void
    {
        $this->em->wrapInTransaction(function () use ($productId, $warehouseId, $quantity, $reference): void {
            $this->reserveNaive($productId, $warehouseId, $quantity, $reference);
        });
    }

    /** @param list<array{productId:int,warehouseId:int,quantity:int}> $lines */
    private function placeOrderD4(string $reference, int $customerId, array $lines): int
    {
        $this->connection->beginTransaction();
        try {
            $orderId = $this->placeOrderMixedBody($reference, $customerId, $lines);
            $this->connection->commit();
            return $orderId;
        } catch (\Throwable $error) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    /** @param list<array{productId:int,warehouseId:int,quantity:int}> $lines */
    private function placeOrderD5(string $reference, int $customerId, array $lines): int
    {
        $order = (new UowBoundary($this->em))->execute(function () use ($reference, $customerId, $lines): Order {
            return $this->buildOrder($reference, $customerId, $lines);
        });
        return (int) $order->id;
    }

    /** @param list<array{productId:int,warehouseId:int,quantity:int}> $lines */
    private function placeOrderD6(string $reference, int $customerId, array $lines): int
    {
        return $this->placeOrderMixedBody($reference, $customerId, $lines);
    }

    /**
     * Pure unit-of-work body: everything is accumulated in memory and written
     * by the single flush performed by the caller or boundary.
     *
     * @param list<array{productId:int,warehouseId:int,quantity:int}> $lines
     */
    private function buildOrder(string $reference, int $customerId, array $lines): Order
    {
        if ($lines === []) {
            throw new RuntimeException('An order requires at least one line');
        }
        $order = new Order($reference, $customerId, self::fixedTime());
        $this->em->persist($order);
        $total = 0;
        foreach ($lines as $line) {
            $product = $this->product($line['productId']);
            $this->reserveNaive($line['productId'], $line['warehouseId'], $line['quantity'], $reference);
            $total += $product->priceMinor * $line['quantity'];
            $this->em->persist(new OrderLine($order, $line['productId'], $line['warehouseId'], $line['quantity'], $product->priceMinor));
        }
        $order->totalMinor = $total;
        return $order;
    }

    /**
     * Mixed body: conditional stock writes hit the database immediately through
     * DBAL while order entities go through the unit of work. Only correct when
     * the caller owns an enclosing transaction (d4); without one (d6) the
     * immediate writes commit independently.
     *
     * @param list<array{productId:int,warehouseId:int,quantity:int}> $lines
     */
    private function placeOrderMixedBody(string $reference, int $customerId, array $lines): int
    {
        if ($lines === []) {
            throw new RuntimeException('An order requires at least one line');
        }
        $order = new Order($reference, $customerId, self::fixedTime());
        $this->em->persist($order);
        $total = 0;
        foreach ($lines as $line) {
            $product = $this->product($line['productId']);
            $this->reserveConditional($line['productId'], $line['warehouseId'], $line['quantity'], $reference);
            $total += $product->priceMinor * $line['quantity'];
            $this->em->persist(new OrderLine($order, $line['productId'], $line['warehouseId'], $line['quantity'], $product->priceMinor));
        }
        $order->totalMinor = $total;
        $this->em->flush();
        return (int) $order->id;
    }

    public function cancelOrder(string $variant, int $orderId): void
    {
        if ($variant === 'd4' || $variant === 'd6') {
            $this->connection->beginTransaction();
            try {
                $this->cancelOrderBody($orderId, true);
                $this->connection->commit();
                return;
            } catch (\Throwable $error) {
                if ($this->connection->isTransactionActive()) {
                    $this->connection->rollBack();
                }
                throw $error;
            }
        }
        $this->cancelOrderBody($orderId, false);
        $this->em->flush();
    }

    private function cancelOrderBody(int $orderId, bool $mixed): void
    {
        $order = $this->order($orderId);
        if ($order->status !== 'pending') {
            throw new RuntimeException('Only pending orders can be cancelled');
        }
        /** @var list<object> $lines */
        $lines = $this->em->createQuery('SELECT l FROM ' . OrderLine::class . ' l WHERE l.order = :order')
            ->setParameter('order', $order)
            ->getResult();
        foreach ($lines as $line) {
            if (!$line instanceof OrderLine) {
                continue;
            }
            if ($mixed) {
                $this->releaseConditional($line->productId, $line->warehouseId, $line->quantity, $order->reference);
            } else {
                $this->releaseNaive($line->productId, $line->warehouseId, $line->quantity, $order->reference);
            }
        }
        $order->status = 'cancelled';
        if ($mixed) {
            $this->em->flush();
        }
    }

    public function confirmPayment(string $variant, int $orderId): void
    {
        $order = $this->order($orderId);
        if ($order->status !== 'pending') {
            throw new RuntimeException('Only pending orders can be paid');
        }
        $payment = new Payment($orderId, $order->totalMinor, 'confirmed', self::fixedTime());
        $this->em->persist($payment);
        $order->status = 'paid';
        $this->em->flush();
    }

    private function product(int $productId): Product
    {
        $product = $this->em->find(Product::class, $productId);
        if (!$product instanceof Product || !$product->active) {
            throw new RuntimeException('Product not found');
        }
        return $product;
    }

    private function order(int $orderId): Order
    {
        $order = $this->em->find(Order::class, $orderId);
        if (!$order instanceof Order) {
            throw new RuntimeException('Order not found');
        }
        return $order;
    }

    private function stockLevel(int $productId, int $warehouseId): StockLevel
    {
        $stock = $this->em->find(StockLevel::class, ['productId' => $productId, 'warehouseId' => $warehouseId]);
        if (!$stock instanceof StockLevel) {
            throw new RuntimeException('Stock level not found');
        }
        return $stock;
    }

    private function reserveNaive(int $productId, int $warehouseId, int $quantity, string $reference): void
    {
        if ($quantity <= 0) {
            throw new RuntimeException('Quantity must be positive');
        }
        $stock = $this->stockLevel($productId, $warehouseId);
        if ($stock->onHand - $stock->reserved < $quantity) {
            throw new RuntimeException('Insufficient available stock');
        }
        $stock->reserved += $quantity;
        $this->em->persist(new StockMovement($productId, $warehouseId, 0, 'reserve', $reference, self::fixedTime()));
    }

    private function releaseNaive(int $productId, int $warehouseId, int $quantity, string $reference): void
    {
        $stock = $this->stockLevel($productId, $warehouseId);
        if ($stock->reserved < $quantity) {
            throw new RuntimeException('Cannot release more than the reserved quantity');
        }
        $stock->reserved -= $quantity;
        $this->em->persist(new StockMovement($productId, $warehouseId, 0, 'release', $reference, self::fixedTime()));
    }

    private function reserveConditional(int $productId, int $warehouseId, int $quantity, string $reference): void
    {
        if ($quantity <= 0) {
            throw new RuntimeException('Quantity must be positive');
        }
        $updated = $this->connection->executeStatement(
            'UPDATE stock_levels SET reserved = reserved + ? WHERE product_id = ? AND warehouse_id = ? AND on_hand - reserved >= ?',
            [$quantity, $productId, $warehouseId, $quantity],
        );
        if ((int) $updated !== 1) {
            throw new RuntimeException('Insufficient available stock');
        }
        $this->connection->executeStatement(
            'INSERT INTO stock_movements (product_id, warehouse_id, quantity_delta, reason, reference, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$productId, $warehouseId, 0, 'reserve', $reference, self::fixedTime()->format('Y-m-d H:i:sP')],
        );
    }

    private function releaseConditional(int $productId, int $warehouseId, int $quantity, string $reference): void
    {
        $updated = $this->connection->executeStatement(
            'UPDATE stock_levels SET reserved = reserved - ? WHERE product_id = ? AND warehouse_id = ? AND reserved >= ?',
            [$quantity, $productId, $warehouseId, $quantity],
        );
        if ((int) $updated !== 1) {
            throw new RuntimeException('Cannot release more than the reserved quantity');
        }
        $this->connection->executeStatement(
            'INSERT INTO stock_movements (product_id, warehouse_id, quantity_delta, reason, reference, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$productId, $warehouseId, 0, 'release', $reference, self::fixedTime()->format('Y-m-d H:i:sP')],
        );
    }
}
