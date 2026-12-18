<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

use Kaly\Db\Database;
use Kaly\Db\QueryEvent;
use PDO;
use RuntimeException;
use Throwable;

/** Worker-reusable database resource with explicit transaction ownership. */
final class RuntimeDatabase implements ResetInterface
{
    private ?Database $database = null;
    private bool $connected = false;

    public function __construct(
        private readonly string $dsn,
        private readonly string $user,
        private readonly string $password,
        private readonly string $schema,
        private readonly RuntimeMetrics $metrics,
        private readonly bool $persistentPdo = false,
    ) {}

    public function database(): Database
    {
        if ($this->database !== null) {
            if ($this->connected) {
                $this->metrics->connectionsReused++;
            }
            return $this->database;
        }

        $this->database = new Database(
            function (): PDO {
                $pdo = PDO::connect($this->dsn, $this->user, $this->password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_PERSISTENT => $this->persistentPdo,
                ]);
                $pdo->exec('SET search_path TO ' . $this->schema);
                $this->connected = true;
                $this->metrics->connectionsCreated++;
                return $pdo;
            },
            observer: function (QueryEvent $event): void {
                $this->metrics->sqlStatements++;
                $this->metrics->recordPhase('sql', $event->durationMs);
            },
        );
        return $this->database;
    }

    /**
     * @template T
     * @param callable(Database):T $operation
     * @return T
     */
    public function transactional(callable $operation): mixed
    {
        $db = $this->database();
        $pdo = $db->pdo();
        $started = hrtime(true);
        $pdo->beginTransaction();
        $this->metrics->transactionControlStatements++;
        try {
            $result = $operation($db);
            $pdo->commit();
            $this->metrics->transactionControlStatements++;
            return $result;
        } catch (Throwable $failure) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
                $this->metrics->transactionControlStatements++;
            }
            throw $failure;
        } finally {
            $this->metrics->recordPhase('transactionLifetime', ((float) hrtime(true) - $started) / 1e6);
        }
    }

    /** @return list<array<string,mixed>> */
    public function products(int $limit = 5): array
    {
        return $this->database()->fetchAll(
            'SELECT id, sku, name, price_minor FROM rs_products WHERE active = TRUE ORDER BY id LIMIT ?',
            [$limit],
        );
    }

    public function writeSyntheticOrder(string $reference, string $user, string $organization, bool $failAfterWrite): int
    {
        $result = $this->transactional(function (Database $db) use ($reference, $user, $organization, $failAfterWrite): int {
            $orderId = (int) $db->fetchValue(
                'INSERT INTO rs_orders (reference, username, organization, status, total_minor, created_at) VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
                [$reference, $user, $organization, 'pending', 1234, '2026-01-01 00:00:00+00'],
            );
            $db->execute(
                'INSERT INTO rs_order_lines (order_id, sku, quantity, unit_price_minor) VALUES (?, ?, ?, ?)',
                [$orderId, 'runtime-shift-product-1', 2, 617],
            );
            if ($failAfterWrite) {
                throw new RuntimeException('Synthetic business failure after write');
            }
            return $orderId;
        });
        return $result;
    }

    public function backendPid(): int
    {
        return (int) $this->database()->fetchValue('SELECT pg_backend_pid()');
    }

    /** @return array<string,int> */
    public function stateCounts(): array
    {
        $db = $this->database();
        return [
            'orders' => (int) $db->fetchValue('SELECT count(*) FROM rs_orders'),
            'orderLines' => (int) $db->fetchValue('SELECT count(*) FROM rs_order_lines'),
        ];
    }

    public function transactionOpen(): bool
    {
        return $this->database !== null && $this->database->pdo()->inTransaction();
    }

    public function reset(): void
    {
        if ($this->database === null || !$this->connected) {
            return;
        }
        $pdo = $this->database->pdo();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
            $this->metrics->transactionControlStatements++;
            $this->metrics->rollbackRecoveries++;
        }
    }

    /** Release the current connection resource while retaining this worker-level manager. */
    public function rotateConnection(): void
    {
        if ($this->database === null) {
            return;
        }
        if ($this->connected) {
            $this->reset();
            $this->metrics->connectionsReleased++;
        }
        $this->database = null;
        $this->connected = false;
    }
}
