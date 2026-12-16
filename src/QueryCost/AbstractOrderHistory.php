<?php

declare(strict_types=1);

namespace HeavyWorld\QueryCost;

use Kaly\Db\Database;
use RuntimeException;

abstract readonly class AbstractOrderHistory implements OrderHistory
{
    public function __construct(protected Database $db) {}

    /** @return array{id:int,email:string,name:string} */
    protected function customer(int $customerId): array
    {
        $row = $this->db->fetchOne('SELECT id, email, name FROM customers WHERE id = ?', [$customerId]);
        if ($row === null) {
            throw new RuntimeException('Customer not found');
        }
        return ['id' => (int) $row['id'], 'email' => (string) $row['email'], 'name' => (string) $row['name']];
    }

    /** @return list<array{id:int,reference:string,status:string,total_minor:int}> */
    protected function orders(int $customerId): array
    {
        /** @var list<array{id:int,reference:string,status:string,total_minor:int}> */
        return $this->db->fetchAll('SELECT id, reference, status, total_minor FROM orders WHERE customer_id = ? ORDER BY id', [$customerId]);
    }

    /** @param list<int> $orderIds */
    protected static function placeholders(array $orderIds): string
    {
        return implode(',', array_fill(0, count($orderIds), '?'));
    }

    /**
     * @param list<array<string,mixed>> $orders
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

    /**
     * @param array<string,mixed> $row
     * @return array{productId:int,productName:string,quantity:int,unitPriceMinor:int}
     */
    protected static function line(array $row): array
    {
        return [
            'productId' => (int) $row['product_id'],
            'productName' => (string) $row['product_name'],
            'quantity' => (int) $row['quantity'],
            'unitPriceMinor' => (int) $row['unit_price_minor'],
        ];
    }
}
