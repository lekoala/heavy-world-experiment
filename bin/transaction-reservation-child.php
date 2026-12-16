#!/usr/bin/env php
<?php

declare(strict_types=1);

use HeavyWorld\Domain\Inventory;
use HeavyWorld\Infra\NestedTransactionBoundary;
use HeavyWorld\TransactionCost\NativeSqlTransactionBoundary;
use HeavyWorld\TransactionCost\ParticipatingTransactionBoundary;
use Kaly\Db\Database;
use Kaly\Db\TransactionManager;

require dirname(__DIR__) . '/vendor/autoload.php';

$schema = (string) ($argv[1] ?? '');
$variant = (string) ($argv[2] ?? '');
if (!preg_match('/^[a-z0-9_]+$/', $schema) || !in_array($variant, ['t1', 't2', 't3'], true)) {
    echo json_encode(['outcome' => 'error', 'message' => 'invalid arguments'], JSON_THROW_ON_ERROR);
    exit(2);
}

try {
    usleep(10000);
    $pdo = new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $pdo->exec('SET search_path TO ' . $schema);
    $db = new Database($pdo);
    $transactions = new TransactionManager($db);
    $boundary = match ($variant) {
        't1' => new NestedTransactionBoundary($transactions),
        't2' => new ParticipatingTransactionBoundary($transactions),
        't3' => new NativeSqlTransactionBoundary($transactions),
    };
    $inventory = new Inventory($db, $boundary, $variant === 't3');
    $backendFile = (string) ($argv[3] ?? '');
    if ($backendFile !== '') {
        $pidStatement = $pdo->query('SELECT pg_backend_pid()');
        if ($pidStatement === false) {
            throw new RuntimeException('Cannot read backend pid');
        }
        file_put_contents($backendFile, (string) $pidStatement->fetchColumn());
    }
    $started = microtime(true);
    $inventory->reserveStock(1, 1, 1, 'tc-concurrent-' . bin2hex(random_bytes(3)));
    echo json_encode(['outcome' => 'reserved', 'durationMs' => round((microtime(true) - $started) * 1000, 3)], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    echo json_encode(['outcome' => 'error', 'message' => $error->getMessage(), 'class' => $error::class], JSON_THROW_ON_ERROR);
}
