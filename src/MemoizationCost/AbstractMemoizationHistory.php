<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

use HeavyWorld\QueryCost\OrderHistory;
use Kaly\Db\Database;

/**
 * Demand-instrumented order-history base. Same observable result and same SQL
 * shapes as the P2 efficient implementation; every logical read is recorded
 * on the DemandRecorder whether or not it reaches the database. Customer
 * reads pass through the gateway, which is where scoped memoization may sit.
 */
abstract readonly class AbstractMemoizationHistory implements OrderHistory
{
    public function __construct(
        protected Database $db,
        protected DemandRecorder $demand,
        protected CustomerGateway $customers,
    ) {}

    /** @return array{id:int,email:string,name:string} */
    protected function customer(int $customerId): array
    {
        return $this->customers->read($customerId);
    }

    /** @return list<array{id:int,customer_id:int,reference:string,status:string,total_minor:int}> */
    protected function orderRows(int $customerId): array
    {
        $this->demand->request('orders');
        /** @var list<array{id:int,customer_id:int,reference:string,status:string,total_minor:int}> */
        return $this->db->fetchAll('SELECT id, customer_id, reference, status, total_minor FROM orders WHERE customer_id = ? ORDER BY id', [$customerId]);
    }

    /**
     * @param list<int> $orderIds
     * @return array<int,list<array{productId:int,productName:string,quantity:int,unitPriceMinor:int}>>
     */
    protected function lineRows(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $this->demand->request('lines');
        $in = implode(',', array_fill(0, count($orderIds), '?'));
        $rows = $this->db->fetchAll('SELECT l.order_id, l.product_id, l.quantity, l.unit_price_minor, p.name AS product_name FROM order_lines l JOIN products p ON p.id = l.product_id WHERE l.order_id IN (' . $in . ') ORDER BY l.id', $orderIds);
        $byOrder = [];
        foreach ($rows as $row) {
            $byOrder[(int) $row['order_id']][] = [
                'productId' => (int) $row['product_id'],
                'productName' => (string) $row['product_name'],
                'quantity' => (int) $row['quantity'],
                'unitPriceMinor' => (int) $row['unit_price_minor'],
            ];
        }
        return $byOrder;
    }

    /**
     * @param list<int> $orderIds
     * @return array<int,string>
     */
    protected function paymentRows(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $this->demand->request('payments');
        $in = implode(',', array_fill(0, count($orderIds), '?'));
        $rows = $this->db->fetchAll('SELECT order_id, status FROM payments WHERE order_id IN (' . $in . ')', $orderIds);
        $byOrder = [];
        foreach ($rows as $row) {
            $byOrder[(int) $row['order_id']] = (string) $row['status'];
        }
        return $byOrder;
    }

    /**
     * Real ownership invariant: every returned order must belong to the
     * customer row used for the check. Consumes the iterated order, so the
     * guard is a genuine verification rather than a synthetic read.
     *
     * @param array{id:int,email:string,name:string} $customer
     * @param list<array{id:int,customer_id:int,reference:string,status:string,total_minor:int}> $orders
     */
    protected static function verifyOwnership(array $customer, array $orders): void
    {
        foreach ($orders as $order) {
            if ((int) $order['customer_id'] !== $customer['id']) {
                throw new \RuntimeException('Order ownership mismatch');
            }
        }
    }

    /**
     * @param array{id:int,email:string,name:string} $customer
     * @param list<array{id:int,customer_id:int,reference:string,status:string,total_minor:int}> $orders
     * @param array<int,list<array{productId:int,productName:string,quantity:int,unitPriceMinor:int}>> $linesByOrder
     * @param array<int,string> $paymentByOrder
     * @return array<string,mixed>
     */
    protected static function assemble(array $customer, array $orders, array $linesByOrder, array $paymentByOrder): array
    {
        $result = [];
        foreach ($orders as $order) {
            $orderId = (int) $order['id'];
            $result[] = [
                'id' => $orderId,
                'reference' => (string) $order['reference'],
                'status' => (string) $order['status'],
                'totalMinor' => (int) $order['total_minor'],
                'paymentStatus' => $paymentByOrder[$orderId] ?? null,
                'lines' => $linesByOrder[$orderId] ?? [],
            ];
        }
        return ['customer' => $customer, 'orders' => $result];
    }

}
