<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
$schema = getenv('RUNTIME_SHIFT_SCHEMA') ?: 'runtime_shift';
if (!preg_match('/^[a-z][a-z0-9_]*$/', $schema)) {
    throw new RuntimeException('Invalid schema name');
}

$pdo = PDO::connect($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
$pdo->exec('CREATE SCHEMA ' . $schema);
$pdo->exec('SET search_path TO ' . $schema);
$pdo->exec(<<<'SQL'
CREATE TABLE rs_products (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    sku TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    price_minor INTEGER NOT NULL CHECK (price_minor >= 0),
    active BOOLEAN NOT NULL DEFAULT TRUE
);
CREATE TABLE rs_orders (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    reference TEXT NOT NULL UNIQUE,
    username TEXT NOT NULL,
    organization TEXT NOT NULL,
    status TEXT NOT NULL,
    total_minor INTEGER NOT NULL CHECK (total_minor >= 0),
    created_at TIMESTAMPTZ NOT NULL
);
CREATE TABLE rs_order_lines (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES rs_orders(id) ON DELETE CASCADE,
    sku TEXT NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    unit_price_minor INTEGER NOT NULL CHECK (unit_price_minor >= 0)
);
SQL);
$pdo->exec("INSERT INTO rs_products (sku, name, price_minor, active)
    SELECT 'runtime-shift-product-' || g, 'Produit synthétique ' || g, 500 + g * 17, TRUE
    FROM generate_series(1, 20) g");

echo json_encode([
    'schema' => $schema,
    'products' => 20,
    'php' => PHP_VERSION,
    'postgres' => (string) $pdo->query('SHOW server_version')->fetchColumn(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
