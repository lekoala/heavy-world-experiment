<?php

declare(strict_types=1);

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
$schema = 'real_site';

$pdo = PDO::connect($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
$pdo->exec('CREATE SCHEMA ' . $schema);
$pdo->exec(<<<'SQL'
CREATE TABLE real_site.rs_products (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    sku TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    price_minor INTEGER NOT NULL CHECK (price_minor >= 0),
    active BOOLEAN NOT NULL DEFAULT TRUE,
    category INTEGER NOT NULL CHECK (category >= 0),
    stock INTEGER NOT NULL CHECK (stock >= 0)
);
CREATE TABLE real_site.rs_orders (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    reference TEXT NOT NULL UNIQUE,
    username TEXT NOT NULL,
    organization TEXT NOT NULL,
    status TEXT NOT NULL,
    total_minor INTEGER NOT NULL CHECK (total_minor >= 0),
    created_at TIMESTAMPTZ NOT NULL
);
CREATE TABLE real_site.rs_order_lines (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES real_site.rs_orders(id) ON DELETE CASCADE,
    sku TEXT NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    unit_price_minor INTEGER NOT NULL CHECK (unit_price_minor >= 0)
);
SQL);
$pdo->exec("INSERT INTO real_site.rs_products (sku, name, price_minor, active, category, stock)
    SELECT 'real-site-product-' || g, 'Real site product ' || g, 500 + g * 17, TRUE, g % 20, 100000 + g
    FROM generate_series(1, 10000) g");
$pdo->exec('CREATE INDEX rs_products_category_price_idx ON real_site.rs_products (category, price_minor, id) WHERE active');

echo json_encode([
    'schema' => $schema,
    'products' => 10000,
    'php' => PHP_VERSION,
    'postgres' => (string) $pdo->query('SHOW server_version')->fetchColumn(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
