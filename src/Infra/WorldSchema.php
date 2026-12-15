<?php

declare(strict_types=1);

namespace HeavyWorld\Infra;

use Kaly\Db\Database;
use Kaly\Db\TransactionManager;
use Kaly\Tests\Resource\WorkerContext;
use PDO;
use RuntimeException;

final class WorldSchema
{
    private function __construct(
        public readonly Database $db,
        public readonly TransactionManager $transactions,
        public readonly SqlMetrics $metrics,
        public readonly string $schema,
        private readonly PDO $admin,
    ) {}

    public static function prepare(WorkerContext $context): self
    {
        return self::prepareNamed($context, '');
    }

    public static function prepareNamed(WorkerContext $context, string $suffix): self
    {
        if (!preg_match('/^[a-z0-9_]*$/', $suffix)) {
            throw new RuntimeException('Invalid schema suffix');
        }
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
        $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
        $safeRun = preg_replace('/[^a-z0-9_]/', '', strtolower($context->run->id));
        if (!is_string($safeRun) || $safeRun === '') {
            throw new RuntimeException('Cannot derive a safe schema name');
        }
        $base = 'hw_' . $safeRun . '_w' . $context->id;
        $schema = substr($base, 0, 60 - strlen($suffix)) . $suffix;
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $admin = new PDO($dsn, $user, $password, $options);
        $admin->exec('CREATE SCHEMA ' . $schema);

        $metrics = new SqlMetrics();
        $metrics->connectionCount++;
        try {
            $pdo = new MeteredPdo($dsn, $user, $password, $options, $metrics);
            $metrics->connectionCount++;
            $pdo->exec('SET search_path TO ' . $schema);
            $db = new Database($pdo, observer: static function (\Kaly\Db\QueryEvent $event) use ($metrics): void {
                $metrics->observe($event);
            });
            $db->executeFile(dirname(__DIR__, 2) . '/schema.sql');
            return new self($db, new TransactionManager($db), $metrics, $schema, $admin);
        } catch (\Throwable $error) {
            $admin->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
            throw $error;
        }
    }

    public function independentConnection(): PDO
    {
        return $this->admin;
    }

    public function drop(): void
    {
        $this->admin->exec('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
    }
}
