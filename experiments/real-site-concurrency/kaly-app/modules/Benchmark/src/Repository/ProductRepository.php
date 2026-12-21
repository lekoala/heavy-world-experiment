<?php

declare(strict_types=1);

namespace KalyBenchmark\Repository;

use KalyBenchmark\Database\BenchmarkDatabase;
use RuntimeException;

final readonly class ProductRepository
{
    public function __construct(
        private BenchmarkDatabase $db,
    ) {}

    /** @return array<string,mixed> */
    public function findProduct(int $id): array
    {
        $row = $this->db->fetchOne('SELECT id, sku, name, price_minor FROM real_site.rs_products WHERE id = ?', [$id]);
        if ($row === null) {
            throw new RuntimeException('missing product ' . $id);
        }
        return $this->normalizeProductRow($row);
    }

    /** @return array<string,mixed> */
    public function waitProduct(int $id, float $waitSeconds): array
    {
        $row = $this->db->fetchOne('SELECT id, sku, name, price_minor, pg_sleep(?) FROM real_site.rs_products WHERE id = ?', [$waitSeconds, $id]);
        if ($row === null) {
            throw new RuntimeException('missing product ' . $id);
        }
        unset($row['pg_sleep']);
        return $this->normalizeProductRow($row);
    }

    /** @return list<array<string,mixed>> */
    public function catalogRows(int $category): array
    {
        return array_map(
            $this->normalizeProductRow(...),
            $this->db->fetchAll('SELECT id, sku, name, price_minor FROM real_site.rs_products WHERE active AND category = ? ORDER BY price_minor, id LIMIT 20', [$category]),
        );
    }

    /** @return list<array{category:int,products:int,valueMinor:int}> */
    public function reportRows(): array
    {
        return array_map(static function (array $row): array {
            return [
                'category' => (int) $row['category'],
                'products' => (int) $row['products'],
                'valueMinor' => (int) $row['value_minor'],
            ];
        }, $this->db->fetchAll('SELECT category, count(*) AS products, sum(price_minor) AS value_minor FROM real_site.rs_products WHERE active GROUP BY category ORDER BY category'));
    }

    /** @return array{orderId:int,reference:string,totalMinor:int,items:list<array{productId:int,quantity:int,unitPriceMinor:int}>} */
    public function checkout(string $reference, int $checkoutSequence, int $productCount): array
    {
        [$firstProduct, $secondProduct] = self::checkoutProductIds($checkoutSequence, $productCount);
        $username = ($checkoutSequence % 2) === 0 ? 'user-a' : 'user-b';
        $organization = ($checkoutSequence % 2) === 0 ? 'org-a' : 'org-b';

        return $this->db->transactional(static function (BenchmarkDatabase $tx) use ($reference, $username, $organization, $firstProduct, $secondProduct): array {
            $selected = $tx->fetchAll('SELECT id, price_minor FROM real_site.rs_products WHERE id IN (?,?)', [$firstProduct, $secondProduct]);
            $prices = [];
            foreach ($selected as $row) {
                $prices[(int) $row['id']] = (int) $row['price_minor'];
            }
            if (!isset($prices[$firstProduct], $prices[$secondProduct])) {
                throw new RuntimeException('missing checkout product');
            }
            $items = [
                ['productId' => $firstProduct, 'quantity' => 1, 'unitPriceMinor' => $prices[$firstProduct]],
                ['productId' => $secondProduct, 'quantity' => 2, 'unitPriceMinor' => $prices[$secondProduct]],
            ];
            usort($items, static fn(array $left, array $right): int => $left['productId'] <=> $right['productId']);
            $total = array_sum(array_map(static fn(array $item): int => $item['quantity'] * $item['unitPriceMinor'], $items));

            $orderRow = $tx->fetchOne(
                'INSERT INTO real_site.rs_orders (reference, username, organization, status, total_minor, created_at) VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
                [$reference, $username, $organization, 'pending', $total, '2026-01-01 00:00:00+00'],
            );
            $orderId = (int) ($orderRow['id'] ?? 0);
            $tx->execute(
                'INSERT INTO real_site.rs_order_lines (order_id, sku, quantity, unit_price_minor) VALUES (?, ?, ?, ?), (?, ?, ?, ?)',
                [
                    $orderId, 'real-site-product-' . $items[0]['productId'], $items[0]['quantity'], $items[0]['unitPriceMinor'],
                    $orderId, 'real-site-product-' . $items[1]['productId'], $items[1]['quantity'], $items[1]['unitPriceMinor'],
                ],
            );
            foreach ($items as $item) {
                $tx->execute('UPDATE real_site.rs_products SET stock = stock - ? WHERE id = ?', [$item['quantity'], $item['productId']]);
            }
            return ['orderId' => $orderId, 'reference' => $reference, 'totalMinor' => $total, 'items' => $items];
        });
    }

    /** @return array{0:int,1:int} */
    public static function checkoutProductIds(int $sequence, int $productCount): array
    {
        $first = 1 + (($sequence * 37) % $productCount);
        $second = (($first - 1 + 4999) % $productCount) + 1;
        if ($second === $first && $productCount > 1) {
            $second = ($first % $productCount) + 1;
        }
        return [$first, $second];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function normalizeProductRow(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['sku'] = (string) $row['sku'];
        $row['name'] = (string) $row['name'];
        $row['price_minor'] = (int) $row['price_minor'];
        return $row;
    }
}
