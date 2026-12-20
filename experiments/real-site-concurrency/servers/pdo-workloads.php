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
