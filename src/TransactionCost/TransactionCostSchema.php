<?php

declare(strict_types=1);

namespace HeavyWorld\TransactionCost;

use HeavyWorld\Domain\CustomerRegistry;
use HeavyWorld\Domain\Inventory;
use HeavyWorld\Domain\OrderService;
use HeavyWorld\Domain\ProductCatalog;
use HeavyWorld\Domain\TransactionBoundary;
use HeavyWorld\Infra\MeteredPdo;
use HeavyWorld\Infra\NestedTransactionBoundary;
use HeavyWorld\Infra\SqlMetrics;
use Kaly\Db\Database;
use Kaly\Db\TransactionManager;
use PDO;
use RuntimeException;

final class TransactionCostSchema
{
    private function __construct(
        public readonly Database $db,
        public readonly TransactionManager $transactions,
        public readonly MeteredPdo $pdo,
        public readonly SqlMetrics $metrics,
        public readonly TransactionTaxRecorder $recorder,
        public readonly string $schema,
        private readonly PDO $admin,
        private readonly string $dsn,
        private readonly string $user,
        private readonly string $password,
    ) {}

    public static function create(string $schema, TransactionTaxRecorder $recorder): self
    {
        if (!preg_match('/^[a-z0-9_]+$/', $schema) || strlen($schema) > 60) {
            throw new RuntimeException('Invalid transaction-cost schema name');
        }
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
        $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $admin = new PDO($dsn, $user, $password, $options);
        $admin->exec('CREATE SCHEMA ' . $schema);

        $metrics = new SqlMetrics();
        try {
            $pdo = new MeteredPdo($dsn, $user, $password, $options, $metrics);
            $pdo->setTransactionControlObserver($recorder);
            $pdo->exec('SET search_path TO ' . $schema);
            $db = new Database($pdo, observer: static function (\Kaly\Db\QueryEvent $event) use ($metrics): void {
                $metrics->observe($event);
            });
            $db->executeFile(dirname(__DIR__, 2) . '/schema.sql');
            return new self($db, new TransactionManager($db), $pdo, $metrics, $recorder, $schema, $admin, $dsn, $user, $password);
        } catch (\Throwable $error) {
            $admin->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
            throw $error;
        }
    }

    public function boundary(string $variant): TransactionBoundary
    {
        return match ($variant) {
            't1' => new NestedTransactionBoundary($this->transactions, $this->recorder),
            't2' => new ParticipatingTransactionBoundary($this->transactions, $this->recorder),
            't3' => new NativeSqlTransactionBoundary($this->transactions, $this->recorder),
            default => throw new RuntimeException('Unknown transaction variant: ' . $variant),
        };
    }

    /** @return array{catalog:ProductCatalog,customers:CustomerRegistry,inventory:Inventory,orders:OrderService,boundary:TransactionBoundary} */
    public function services(string $variant): array
    {
        $boundary = $this->boundary($variant);
        $inventory = new Inventory($this->db, $boundary, $variant === 't3');
        return [
            'catalog' => new ProductCatalog($this->db, $boundary),
            'customers' => new CustomerRegistry($this->db, $boundary),
            'inventory' => $inventory,
            'orders' => new OrderService($this->db, $boundary, $inventory),
            'boundary' => $boundary,
        ];
    }

    public function independentPdo(): PDO
    {
        $pdo = new PDO($this->dsn, $this->user, $this->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('SET search_path TO ' . $this->schema);
        return $pdo;
    }

    public function drop(): void
    {
        $this->admin->exec('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
    }
}
