<?php

declare(strict_types=1);

function realSitePdo(bool $persistent = false): PDO
{
    $host = getenv('RS_DB_HOST') ?: '127.0.0.1';
    $port = getenv('RS_DB_PORT') ?: '55432';
    $database = getenv('RS_DB_NAME') ?: 'heavy_world_test';
    $user = getenv('RS_DB_USER') ?: 'heavy';
    $password = getenv('RS_DB_PASSWORD') ?: 'heavy';
    $quote = static fn(string $value): string => "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";

    return PDO::connect('pgsql:host=' . $quote($host) . ';port=' . $port . ';dbname=' . $quote($database), $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_PERSISTENT => $persistent,
    ]);
}


/** @param array<string,mixed> $row @return array<string,mixed> */
function realSiteNormalizeProductRow(array $row): array
{
    $row['id'] = (int) $row['id'];
    $row['sku'] = (string) $row['sku'];
    $row['name'] = (string) $row['name'];
    $row['price_minor'] = (int) $row['price_minor'];
    return $row;
}

/** @return array<string,mixed> */
function realSiteProductRow(PDO $pdo, int $id): array
{
    $statement = $pdo->prepare('SELECT id, sku, name, price_minor FROM real_site.rs_products WHERE id = ?');
    $statement->execute([$id]);
    $row = $statement->fetch();
    if (!is_array($row)) {
        throw new RuntimeException('missing product ' . $id);
    }
    return realSiteNormalizeProductRow($row);
}

/** @return array<string,mixed> */
function realSiteWaitRow(PDO $pdo, int $id, float $waitSeconds): array
{
    $statement = $pdo->prepare('SELECT id, sku, name, price_minor, pg_sleep(?) FROM real_site.rs_products WHERE id = ?');
    $statement->execute([$waitSeconds, $id]);
    $row = $statement->fetch();
    if (!is_array($row)) {
        throw new RuntimeException('missing product ' . $id);
    }
    unset($row['pg_sleep']);
    return realSiteNormalizeProductRow($row);
}

/** @return array{orderId:int,reference:string} */
function realSiteWriteOrder(PDO $pdo, string $reference, int $sequence): array
{
    $user = ($sequence % 2) === 0 ? 'user-a' : 'user-b';
    $organization = ($sequence % 2) === 0 ? 'org-a' : 'org-b';
    $pdo->beginTransaction();
    try {
        $insertOrder = $pdo->prepare('INSERT INTO real_site.rs_orders (reference, username, organization, status, total_minor, created_at) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
        $insertOrder->execute([$reference, $user, $organization, 'pending', 1234, '2026-01-01 00:00:00+00']);
        $orderId = (int) $insertOrder->fetchColumn();
        $insertLine = $pdo->prepare('INSERT INTO real_site.rs_order_lines (order_id, sku, quantity, unit_price_minor) VALUES (?, ?, ?, ?)');
        $insertLine->execute([$orderId, 'real-site-product-1', 2, 617]);
        $pdo->commit();
        return ['orderId' => $orderId, 'reference' => $reference];
    } catch (Throwable $failure) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $failure;
    }
}


/** @return array<int,array<string,mixed>> */
function realSiteCatalogRows(PDO $pdo, int $category): array
{
    $statement = $pdo->prepare('SELECT id, sku, name, price_minor FROM real_site.rs_products WHERE active AND category = ? ORDER BY price_minor, id LIMIT 20');
    $statement->execute([$category]);
    return array_map(realSiteNormalizeProductRow(...), $statement->fetchAll());
}

/** @return array<int,array{category:int,products:int,valueMinor:int}> */
function realSiteReportRows(PDO $pdo): array
{
    $rows = $pdo->query('SELECT category, count(*) AS products, sum(price_minor) AS value_minor FROM real_site.rs_products WHERE active GROUP BY category ORDER BY category')->fetchAll();
    return array_map(static function (array $row): array {
        return [
            'category' => (int) $row['category'],
            'products' => (int) $row['products'],
            'valueMinor' => (int) $row['value_minor'],
        ];
    }, $rows);
}

/** @return array{0:int,1:int} */
function realSiteCheckoutProductIds(int $sequence, int $productCount): array
{
    $first = 1 + (($sequence * 37) % $productCount);
    $second = (($first - 1 + 4999) % $productCount) + 1;
    if ($second === $first && $productCount > 1) {
        $second = ($first % $productCount) + 1;
    }
    return [$first, $second];
}

/** @return array{orderId:int,reference:string,totalMinor:int,items:array<int,array{productId:int,quantity:int,unitPriceMinor:int}>} */
function realSiteCheckout(PDO $pdo, string $reference, int $sequence, int $productCount): array
{
    [$firstProduct, $secondProduct] = realSiteCheckoutProductIds($sequence, $productCount);
    $user = ($sequence % 2) === 0 ? 'user-a' : 'user-b';
    $organization = ($sequence % 2) === 0 ? 'org-a' : 'org-b';
    $pdo->beginTransaction();
    try {
        $selectProducts = $pdo->prepare('SELECT id, price_minor FROM real_site.rs_products WHERE id IN (?,?)');
        $selectProducts->execute([$firstProduct, $secondProduct]);
        $prices = [];
        foreach ($selectProducts->fetchAll() as $row) {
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

        $insertOrder = $pdo->prepare('INSERT INTO real_site.rs_orders (reference, username, organization, status, total_minor, created_at) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
        $insertOrder->execute([$reference, $user, $organization, 'pending', $total, '2026-01-01 00:00:00+00']);
        $orderId = (int) $insertOrder->fetchColumn();
        $insertLines = $pdo->prepare('INSERT INTO real_site.rs_order_lines (order_id, sku, quantity, unit_price_minor) VALUES (?, ?, ?, ?), (?, ?, ?, ?)');
        $insertLines->execute([
            $orderId, 'real-site-product-' . $items[0]['productId'], $items[0]['quantity'], $items[0]['unitPriceMinor'],
            $orderId, 'real-site-product-' . $items[1]['productId'], $items[1]['quantity'], $items[1]['unitPriceMinor'],
        ]);
        $updateStock = $pdo->prepare('UPDATE real_site.rs_products SET stock = stock - ? WHERE id = ?');
        foreach ($items as $item) {
            $updateStock->execute([$item['quantity'], $item['productId']]);
        }
        $pdo->commit();
        return ['orderId' => $orderId, 'reference' => $reference, 'totalMinor' => $total, 'items' => $items];
    } catch (Throwable $failure) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $failure;
    }
}

/** @param array<string,string> $query @return array<string,mixed> */
function realSiteHandlePdo(?PDO $pdo, string $workload, array $query): array
{
    $sequence = (int) ($query['seq'] ?? 0);
    if ($workload === 'static') {
        return ['workload' => 'static', 'sequence' => $sequence];
    }
    if ($pdo === null) {
        throw new RuntimeException('database workload requires a PDO connection');
    }
    $id = max(1, (int) ($query['id'] ?? 1));
    if ($workload === 'read') {
        return ['workload' => 'read', 'sequence' => $sequence, 'row' => realSiteProductRow($pdo, $id)];
    }
    if ($workload === 'catalog') {
        return ['workload' => 'catalog', 'sequence' => $sequence, 'rows' => realSiteCatalogRows($pdo, ((int) ($query['category'] ?? 0)) % 20)];
    }
    if ($workload === 'report') {
        return ['workload' => 'report', 'sequence' => $sequence, 'rows' => realSiteReportRows($pdo)];
    }
    if ($workload === 'checkout') {
        $reference = (string) ($query['ref'] ?? '');
        if ($reference === '') {
            throw new InvalidArgumentException('missing checkout reference');
        }
        $productCount = max(2, (int) ($query['count'] ?? 10000));
        $checkoutSequence = max(0, (int) ($query['checkoutSeq'] ?? $sequence));
        return ['workload' => 'checkout', 'sequence' => $sequence] + realSiteCheckout($pdo, $reference, $checkoutSequence, $productCount);
    }
    if ($workload === 'wait') {
        $waitMs = max(0, (int) ($query['ms'] ?? 50));
        return [
            'workload' => 'wait',
            'sequence' => $sequence,
            'waitMs' => $waitMs,
            'row' => realSiteWaitRow($pdo, $id, $waitMs / 1000),
        ];
    }
    if ($workload === 'write') {
        $reference = (string) ($query['ref'] ?? '');
        if ($reference === '') {
            throw new InvalidArgumentException('missing write reference');
        }
        return ['workload' => 'write', 'sequence' => $sequence] + realSiteWriteOrder($pdo, $reference, $sequence);
    }
    throw new InvalidArgumentException('unknown workload ' . $workload);
}
