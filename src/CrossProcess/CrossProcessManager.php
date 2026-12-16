<?php

declare(strict_types=1);

namespace HeavyWorld\CrossProcess;

use HeavyWorld\Domain\CustomerRegistry;
use HeavyWorld\Domain\Inventory;
use HeavyWorld\Domain\OrderService;
use HeavyWorld\Domain\ProductCatalog;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\Infra\MeteredPdo;
use HeavyWorld\Infra\NestedTransactionBoundary;
use HeavyWorld\Infra\SqlMetrics;
use Kaly\Db\Database;
use Kaly\Db\TransactionManager;
use PDO;
use RuntimeException;
use Throwable;

final class CrossProcessManager
{
    /** @var list<string> */
    private const array MUTABLE_TABLES = [
        'categories',
        'products',
        'warehouses',
        'stock_levels',
        'customers',
        'orders',
        'order_lines',
        'stock_movements',
        'payments',
    ];

    /** @var list<string> */
    private const array DELETE_ORDER = [
        'payments',
        'stock_movements',
        'order_lines',
        'stock_levels',
        'orders',
        'customers',
        'products',
        'warehouses',
        'categories',
    ];

    /** @var list<string> */
    private const array INSERT_ORDER = [
        'categories',
        'products',
        'warehouses',
        'stock_levels',
        'customers',
        'orders',
        'order_lines',
        'stock_movements',
        'payments',
    ];

    /** @var array<string,array{dirtyTracking:bool,verify:bool,truncate:bool}> */
    private const array RESTORATION_VARIANTS = [
        'r0' => ['dirtyTracking' => true, 'verify' => true, 'truncate' => false],
        'r1' => ['dirtyTracking' => false, 'verify' => true, 'truncate' => false],
        'r2' => ['dirtyTracking' => true, 'verify' => false, 'truncate' => false],
        'r3' => ['dirtyTracking' => true, 'verify' => true, 'truncate' => true],
        'r4' => ['dirtyTracking' => true, 'verify' => false, 'truncate' => true],
    ];

    public function __construct(
        private readonly Runtime $runtime,
    ) {}

    public static function initialize(string $runtimeFile, string $run, string $strategy, string $profileName, string $restorationVariant = 'r0'): self
    {
        if (!in_array($strategy, ['e1', 'e2', 'e3', 'e4', 'e5'], true)) {
            throw new RuntimeException('Unknown cross-process strategy: ' . $strategy);
        }
        if (!array_key_exists($restorationVariant, self::RESTORATION_VARIANTS)) {
            throw new RuntimeException('Unknown restoration variant: ' . $restorationVariant);
        }
        if (!in_array($strategy, ['e2', 'e4'], true) && $restorationVariant !== 'r0') {
            throw new RuntimeException('Restoration variants apply only to E2/E4 SQL restoration');
        }
        if ($strategy === 'e4' && !self::RESTORATION_VARIANTS[$restorationVariant]['dirtyTracking']) {
            throw new RuntimeException('E4 dirty-only restoration requires dirty-tracking infrastructure');
        }
        if (!preg_match('/^[a-z0-9]+$/', $run)) {
            throw new RuntimeException('Run id must be lowercase alphanumeric');
        }
        $profile = self::profile($profileName);
        $runtime = Runtime::create($runtimeFile, [
            'run' => $run,
            'strategy' => $strategy,
            'profile' => $profile->name,
            'schema' => 'xpi_' . $run,
            'templateDatabase' => 'xpi_tpl_' . $run,
            'database' => 'xpi_db_' . $run,
            'restorationVariant' => $restorationVariant,
            'sequenceContract' => 'rollback-increments-are-outside-isolation; successful restorations transactionally restore next sequence values, not exact catalog state',
        ]);
        @unlink($runtime->eventsFile());
        $manager = new self($runtime);
        $manager->dropArtifacts();
        if ($strategy === 'e3') {
            $manager->initializeTemplateDatabase($profile);
        } else {
            $manager->initializeSchema($profile);
        }
        return $manager;
    }

    public static function profile(string $name): WorldProfile
    {
        return match ($name) {
            'probe' => WorldProfile::probe(),
            'small' => WorldProfile::small(),
            'standard' => WorldProfile::standard(),
            'heavy' => WorldProfile::heavy(),
            default => throw new RuntimeException('Unknown profile: ' . $name),
        };
    }

    /** @return array<string,mixed> */
    public function ensureClean(): array
    {
        $start = microtime(true);
        $strategy = (string) $this->runtime->data['strategy'];
        return match ($strategy) {
            'e1' => $this->rebuildThroughServices(),
            'e2' => $this->restoreFromReference(false),
            'e3' => $this->restoreFromTemplate(),
            'e4' => $this->restoreWhenDirty(),
            'e5' => ['action' => 'shared-negative-control', 'restored' => false, 'durationMs' => $this->elapsed($start)],
            default => throw new RuntimeException('Unknown strategy'),
        };
    }

    /** @return array<string,mixed> */
    private function rebuildThroughServices(): array
    {
        $start = microtime(true);
        $connection = $this->connection();
        $transactions = $connection['transactions'];
        $metrics = $connection['metrics'];
        $metrics->phase = 'seed';
        $transactions->begin();
        try {
            $this->clearMutableData($connection['db']);
            $this->seeder($connection['db'], $transactions)->seed($this->profileInstance());
            $transactions->commit();
        } catch (Throwable $error) {
            if ($transactions->depth() > 0) {
                $transactions->rollBack();
            }
            MetricsRecorder::append($this->runtime, 'world_build_failed', ['durationMs' => $this->elapsed($start)]);
            throw $error;
        } finally {
            $metrics->phase = 'setup';
        }
        $duration = $this->elapsed($start);
        MetricsRecorder::append($this->runtime, 'world_build', [
            'durationMs' => $duration,
            'sqlCount' => $metrics->seedSqlCount,
            'transactionSqlCount' => $metrics->transactionSqlCount,
        ]);
        return ['action' => 'rebuild-through-services', 'restored' => true, 'durationMs' => $duration];
    }

    /** @return array<string,mixed> */
    private function restoreWhenDirty(): array
    {
        $checkStart = microtime(true);
        $connection = $this->connection();
        $db = $connection['db'];
        $transactions = $connection['transactions'];
        $metrics = $connection['metrics'];
        $metrics->phase = 'test';
        $restorationStarted = false;
        $transactions->begin();
        try {
            $this->acquireRestorationLock($db);
            $dirty = $this->isDirty($db);
            $checkDuration = $this->elapsed($checkStart);
            $checkSqlCount = $metrics->testSqlCount;
            $checkTransactionSqlCount = $metrics->transactionSqlCount;
            if (!$dirty) {
                $transactions->commit();
                MetricsRecorder::append($this->runtime, 'dirty_check', [
                    'durationMs' => $checkDuration,
                    'dirty' => false,
                    'sqlCount' => $checkSqlCount,
                    'transactionSqlCount' => $metrics->transactionSqlCount,
                ]);
                MetricsRecorder::append($this->runtime, 'restoration_skipped');
                return ['action' => 'skip-clean-world', 'restored' => false, 'durationMs' => $this->elapsed($checkStart)];
            }
            MetricsRecorder::append($this->runtime, 'dirty_check', [
                'durationMs' => $checkDuration,
                'dirty' => true,
                'sqlCount' => $checkSqlCount,
                'transactionSqlCount' => $checkTransactionSqlCount,
            ]);
            $restorationStart = microtime(true);
            $restorationSqlStart = $metrics->testSqlCount;
            $restorationTransactionSqlStart = $metrics->transactionSqlCount;
            $restorationStarted = true;
            $this->restoreReferenceRows($db);
            $transactions->commit();
            $restorationDuration = $this->elapsed($restorationStart);
            MetricsRecorder::append($this->runtime, 'restoration', [
                'mechanism' => 'insert-select',
                'onlyBecauseDirty' => true,
                'durationMs' => $restorationDuration,
                'sqlCount' => $metrics->testSqlCount - $restorationSqlStart,
                'transactionSqlCount' => $metrics->transactionSqlCount - $restorationTransactionSqlStart,
            ]);
            return ['action' => 'restore-insert-select', 'restored' => true, 'durationMs' => $this->elapsed($checkStart)];
        } catch (Throwable $error) {
            if ($transactions->depth() > 0) {
                $transactions->rollBack();
            }
            if ($restorationStarted) {
                MetricsRecorder::append($this->runtime, 'restoration_failed', ['durationMs' => $this->elapsed($checkStart)]);
            }
            throw $error;
        } finally {
            $metrics->phase = 'setup';
        }
    }

    /** @return array<string,mixed> */
    private function restoreFromReference(bool $onlyBecauseDirty): array
    {
        $start = microtime(true);
        $connection = $this->connection();
        $db = $connection['db'];
        $transactions = $connection['transactions'];
        $metrics = $connection['metrics'];
        $metrics->phase = 'test';
        $transactions->begin();
        try {
            $this->acquireRestorationLock($db);
            $this->restoreReferenceRows($db);
            $transactions->commit();
        } catch (Throwable $error) {
            if ($transactions->depth() > 0) {
                $transactions->rollBack();
            }
            MetricsRecorder::append($this->runtime, 'restoration_failed', ['durationMs' => $this->elapsed($start)]);
            throw $error;
        } finally {
            $metrics->phase = 'setup';
        }
        $duration = $this->elapsed($start);
        MetricsRecorder::append($this->runtime, 'restoration', [
            'mechanism' => $this->restorationMechanism(),
            'onlyBecauseDirty' => $onlyBecauseDirty,
            'durationMs' => $duration,
            'sqlCount' => $metrics->testSqlCount,
            'transactionSqlCount' => $metrics->transactionSqlCount,
        ]);
        return ['action' => 'restore-insert-select', 'restored' => true, 'durationMs' => $duration];
    }

    private function restoreReferenceRows(Database $db, ?callable $afterSequenceRestoration = null): void
    {
        if ($this->restorationVariantUsesDirtyTracking()) {
            $db->execute("SET LOCAL hw.restoring = 'on'");
        }
        if ($this->restorationVariantUsesTruncate()) {
            $db->execute('TRUNCATE ' . implode(', ', self::MUTABLE_TABLES) . ' RESTART IDENTITY');
        } else {
            foreach (self::DELETE_ORDER as $table) {
                $db->execute('DELETE FROM ' . $table);
            }
        }
        foreach (self::INSERT_ORDER as $table) {
            $db->execute('INSERT INTO ' . $table . ' OVERRIDING SYSTEM VALUE SELECT * FROM ref_' . $table);
        }
        $this->restoreSequences($db);
        if ($afterSequenceRestoration !== null) {
            $afterSequenceRestoration();
        }
        if ($this->restorationVariantVerifies()) {
            $this->assertMatchesReference($db);
        }
        if ($this->restorationVariantUsesDirtyTracking()) {
            $db->execute(
                'UPDATE world_dirty SET dirty = FALSE, restore_token = restore_token + 1, restored_at = ? WHERE id = 1',
                [Inventory::FIXED_TIME],
            );
        }
    }

    /** @return array<string,mixed> */
    private function restoreFromTemplate(bool $countAsRestoration = true): array
    {
        $start = microtime(true);
        $database = (string) $this->runtime->data['database'];
        $template = (string) $this->runtime->data['templateDatabase'];
        $admin = $this->adminPdo();
        $admin->exec('DROP DATABASE IF EXISTS ' . $database . ' WITH (FORCE)');
        $admin->exec('CREATE DATABASE ' . $database . ' TEMPLATE ' . $template);
        $duration = $this->elapsed($start);
        MetricsRecorder::append($this->runtime, $countAsRestoration ? 'restoration' : 'initial_database_clone', [
            'mechanism' => 'database-template',
            'durationMs' => $duration,
            'sqlCount' => 2,
            'transactionSqlCount' => 0,
        ]);
        return ['action' => 'restore-database-template', 'restored' => true, 'durationMs' => $duration];
    }

    /** @return array<string,mixed> */
    public function failRestorationForProbe(): array
    {
        if (!in_array($this->runtime->data['strategy'], ['e2', 'e4'], true)) {
            throw new RuntimeException('The failed-restoration probe requires E2 or E4');
        }
        $connection = $this->connection();
        $transactions = $connection['transactions'];
        $transactions->begin();
        try {
            $connection['db']->execute("SET LOCAL hw.restoring = 'on'");
            $connection['db']->execute('DELETE FROM order_lines');
            throw new RuntimeException('Injected restoration failure');
        } catch (Throwable $error) {
            if ($transactions->depth() > 0) {
                $transactions->rollBack();
            }
            MetricsRecorder::append($this->runtime, 'restoration_failed', [
                'injected' => true,
                'durationMs' => 0.0,
            ]);
            throw $error;
        }
    }

    /** @return array<string,mixed> */
    public function failAfterSequenceRestorationForProbe(): array
    {
        if (!in_array($this->runtime->data['strategy'], ['e2', 'e4'], true)) {
            throw new RuntimeException('The sequence-restoration failure probe requires E2 or E4');
        }
        $connection = $this->connection();
        $transactions = $connection['transactions'];
        $transactions->begin();
        try {
            $this->restoreReferenceRows($connection['db'], static function (): void {
                throw new RuntimeException('Injected sequence restoration failure');
            });
        } catch (Throwable $error) {
            if ($transactions->depth() > 0) {
                $transactions->rollBack();
            }
            MetricsRecorder::append($this->runtime, 'sequence_restoration_failed', [
                'injected' => true,
                'durationMs' => 0.0,
            ]);
            throw $error;
        }
        throw new RuntimeException('Injected sequence restoration failure did not execute');
    }

    /** @return array<string,mixed> */
    public function mutateIndependent(): array
    {
        $connection = $this->connection();
        $connection['metrics']->phase = 'test';
        $reference = 'independent-' . bin2hex(random_bytes(5));
        $orderId = $this->orders($connection['db'], $connection['transactions'])->placeOrder(
            $reference,
            1,
            [['productId' => 1, 'warehouseId' => 1, 'quantity' => 1]],
        );
        MetricsRecorder::append($this->runtime, 'independent_mutation', [
            'sqlCount' => $connection['metrics']->testSqlCount,
            'transactionSqlCount' => $connection['metrics']->transactionSqlCount,
        ]);
        return ['reference' => $reference, 'orderId' => $orderId];
    }

    /** @return array<string,mixed> */
    public function mutateIndependentHeld(int $delayMs, ?callable $beforeCommit = null): array
    {
        $connection = $this->connection();
        $connection['metrics']->phase = 'test';
        $db = $connection['db'];
        $transactions = $connection['transactions'];
        $email = 'held-' . bin2hex(random_bytes(5)) . '@example.test';
        $transactions->begin();
        try {
            $id = (int) $db->fetchValue('INSERT INTO customers (email, name) VALUES (?, ?) RETURNING id', [$email, 'Held writer']);
            if ($beforeCommit !== null) {
                $beforeCommit();
            }
            usleep(max(0, $delayMs) * 1000);
            $transactions->commit();
        } catch (Throwable $error) {
            if ($transactions->depth() > 0) {
                $transactions->rollBack();
            }
            throw $error;
        }
        MetricsRecorder::append($this->runtime, 'independent_mutation', [
            'heldMs' => $delayMs,
            'sqlCount' => $connection['metrics']->testSqlCount,
            'transactionSqlCount' => $connection['metrics']->transactionSqlCount,
        ]);
        return ['email' => $email, 'customerId' => $id];
    }

    /** @return array<string,mixed> */
    public function rollbackProbe(): array
    {
        $connection = $this->connection();
        $db = $connection['db'];
        $transactions = $connection['transactions'];
        $before = $this->sequenceState($connection['pdo']);
        $transactions->begin();
        try {
            $email = 'rollback-' . bin2hex(random_bytes(5)) . '@example.test';
            $id = (int) $db->fetchValue('INSERT INTO customers (email, name) VALUES (?, ?) RETURNING id', [$email, 'Rollback probe']);
            throw new RuntimeException('Injected rollback after insert ' . $id);
        } catch (Throwable) {
            $transactions->rollBack();
        }
        $after = $this->sequenceState($connection['pdo']);
        return [
            'customers' => (int) $db->fetchValue('SELECT COUNT(*) FROM customers'),
            'customerSequenceBefore' => $before,
            'customerSequenceAfter' => $after,
            'contract' => $this->runtime->data['sequenceContract'],
        ];
    }

    /** @return array<string,mixed> */
    public function state(): array
    {
        $connection = $this->connection();
        $db = $connection['db'];
        $counts = [];
        foreach (self::MUTABLE_TABLES as $table) {
            $counts[$table] = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $table);
        }
        return [
            'strategy' => $this->runtime->data['strategy'],
            'counts' => $counts,
            'dirty' => $this->hasDirtyInfrastructure($connection['pdo']) ? $this->isDirty($db) : null,
            'firstProduct' => $db->fetchOne('SELECT id, sku, name, active FROM products ORDER BY id LIMIT 1'),
            'firstOrder' => $db->fetchOne('SELECT id, reference, status, total_minor FROM orders ORDER BY id LIMIT 1'),
            'customerSequence' => $this->sequenceState($connection['pdo']),
            'metrics' => MetricsRecorder::summarize($this->runtime),
        ];
    }

    /** @return array<string,mixed> */
    public function perimeter(): array
    {
        $connection = $this->connection();
        $rows = $connection['db']->fetchAll(
            'SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename',
        );
        $tables = array_map(static fn (array $row): string => (string) $row['tablename'], $rows);
        return [
            'mutable' => self::MUTABLE_TABLES,
            'reference' => array_map(static fn (string $table): string => 'ref_' . $table, self::MUTABLE_TABLES),
            'metadata' => ['world_dirty', 'world_reference_sequences'],
            'actualTables' => $tables,
        ];
    }

    public function dropArtifacts(): void
    {
        $admin = $this->adminPdo();
        $schema = (string) $this->runtime->data['schema'];
        $database = (string) $this->runtime->data['database'];
        $template = (string) $this->runtime->data['templateDatabase'];
        $admin->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
        $admin->exec('DROP DATABASE IF EXISTS ' . $database . ' WITH (FORCE)');
        $admin->exec('DROP DATABASE IF EXISTS ' . $template . ' WITH (FORCE)');
    }

    private function initializeSchema(WorldProfile $profile): void
    {
        $schema = (string) $this->runtime->data['schema'];
        $strategy = (string) $this->runtime->data['strategy'];
        $this->adminPdo()->exec('CREATE SCHEMA ' . $schema);
        if ($strategy === 'e1') {
            $this->installSchemaObjects(false);
            return;
        }

        $dirtyTracking = $strategy === 'e5' || (in_array($strategy, ['e2', 'e4'], true) && $this->restorationVariantUsesDirtyTracking());
        $this->installSchemaObjects($dirtyTracking);
        $this->seedWorld('initial');
        if (in_array($strategy, ['e2', 'e4'], true)) {
            $this->createReferenceSnapshot();
        } elseif ($strategy === 'e5') {
            $connection = $this->connection();
            $connection['db']->execute('UPDATE world_dirty SET dirty = FALSE, updated_at = ? WHERE id = 1', [Inventory::FIXED_TIME]);
        }
    }

    private function initializeTemplateDatabase(WorldProfile $profile): void
    {
        $template = (string) $this->runtime->data['templateDatabase'];
        $clone = (string) $this->runtime->data['database'];
        $start = microtime(true);
        $this->adminPdo()->exec('CREATE DATABASE ' . $template);
        $snapshotCreationMs = $this->elapsed($start);
        $this->runtime->data['database'] = $template;
        $this->runtime->save();
        $this->installSchemaObjects(true);
        $this->seedWorld('initial');
        $connection = $this->connection();
        $connection['db']->execute('UPDATE world_dirty SET dirty = FALSE, updated_at = ? WHERE id = 1', [Inventory::FIXED_TIME]);
        unset($connection);
        $this->runtime->data['database'] = $clone;
        $this->runtime->save();
        MetricsRecorder::append($this->runtime, 'snapshot_creation', [
            'mechanism' => 'database-template',
            'durationMs' => $snapshotCreationMs,
            'sqlCount' => 1,
        ]);
        $this->restoreFromTemplate(false);
    }

    private function installSchemaObjects(bool $dirtyTracking): void
    {
        $connection = $this->connection(false);
        $connection['db']->executeFile(dirname(__DIR__, 2) . '/schema.sql');
        if ((string) $this->runtime->data['strategy'] === 'e1') {
            return;
        }
        $db = $connection['db'];
        $db->execute(
            'CREATE TABLE world_reference_sequences (
                sequence_name TEXT PRIMARY KEY,
                last_value BIGINT NOT NULL,
                is_called BOOLEAN NOT NULL,
                increment_by BIGINT NOT NULL,
                restart_value BIGINT NOT NULL
            )',
        );
        $db->execute(
            "CREATE OR REPLACE FUNCTION world_reference_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                RAISE EXCEPTION 'reference tables are read-only';
            END;
            \$\$",
        );
        if (!$dirtyTracking) {
            return;
        }
        $db->execute(
            'CREATE TABLE world_dirty (
                id SMALLINT PRIMARY KEY CHECK (id = 1),
                dirty BOOLEAN NOT NULL,
                restore_token BIGINT NOT NULL,
                restored_at TIMESTAMPTZ NULL,
                updated_at TIMESTAMPTZ NOT NULL
            )',
        );
        $db->execute('INSERT INTO world_dirty (id, dirty, restore_token, updated_at) VALUES (1, FALSE, 0, ?)', [Inventory::FIXED_TIME]);
        $db->execute(
            "CREATE OR REPLACE FUNCTION world_mark_dirty() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF current_setting('hw.restoring', true) = 'on' THEN
                    RETURN NULL;
                END IF;
                PERFORM pg_advisory_xact_lock_shared(hashtext(TG_TABLE_SCHEMA)::bigint);
                INSERT INTO world_dirty (id, dirty, restore_token, updated_at)
                VALUES (1, TRUE, 0, now())
                ON CONFLICT (id) DO UPDATE
                SET dirty = TRUE, updated_at = now()
                WHERE world_dirty.dirty = FALSE;
                RETURN NULL;
            END;
            \$\$",
        );
        foreach (self::MUTABLE_TABLES as $table) {
            foreach (['insert', 'update', 'delete'] as $operation) {
                $db->execute(
                    'CREATE TRIGGER world_dirty_' . $operation . ' BEFORE ' . strtoupper($operation)
                    . ' ON ' . $table . ' FOR EACH STATEMENT EXECUTE FUNCTION world_mark_dirty()',
                );
            }
            $db->execute('CREATE TRIGGER world_dirty_truncate BEFORE TRUNCATE ON ' . $table . ' FOR EACH STATEMENT EXECUTE FUNCTION world_mark_dirty()');
        }
    }

    private function seedWorld(string $reason): void
    {
        $start = microtime(true);
        $connection = $this->connection();
        $metrics = $connection['metrics'];
        $metrics->phase = 'seed';
        try {
            $this->seeder($connection['db'], $connection['transactions'])->seed($this->profileInstance());
        } finally {
            $metrics->phase = 'setup';
        }
        MetricsRecorder::append($this->runtime, 'world_build', [
            'reason' => $reason,
            'durationMs' => $this->elapsed($start),
            'sqlCount' => $metrics->seedSqlCount,
            'transactionSqlCount' => $metrics->transactionSqlCount,
        ]);
    }

    private function createReferenceSnapshot(): void
    {
        $start = microtime(true);
        $connection = $this->connection();
        $db = $connection['db'];
        $connection['metrics']->phase = 'test';
        foreach (self::MUTABLE_TABLES as $table) {
            $db->execute('CREATE TABLE ref_' . $table . ' AS TABLE ' . $table);
            foreach (['insert', 'update', 'delete'] as $operation) {
                $db->execute(
                    'CREATE TRIGGER ref_' . $table . '_' . $operation . '_guard BEFORE ' . strtoupper($operation)
                    . ' ON ref_' . $table . ' FOR EACH STATEMENT EXECUTE FUNCTION world_reference_guard()',
                );
            }
            $db->execute('CREATE TRIGGER ref_' . $table . '_truncate_guard BEFORE TRUNCATE ON ref_' . $table . ' FOR EACH STATEMENT EXECUTE FUNCTION world_reference_guard()');
        }
        $sequenceNames = $db->fetchAll(
            "SELECT sequencename, increment_by FROM pg_sequences WHERE schemaname = current_schema() AND sequencename LIKE '%_id_seq'",
        );
        foreach ($sequenceNames as $sequenceName) {
            $sequence = (string) $sequenceName['sequencename'];
            if (!preg_match('/^[a-z0-9_]+$/', $sequence)) {
                throw new RuntimeException('Invalid sequence name in PostgreSQL catalog');
            }
            $state = $db->fetchOne('SELECT last_value, is_called FROM ' . $sequence);
            if ($state === null) {
                throw new RuntimeException('Cannot read sequence state: ' . $sequence);
            }
            $lastValue = (int) $state['last_value'];
            $isCalled = (bool) $state['is_called'];
            $incrementBy = (int) $sequenceName['increment_by'];
            $restartValue = $isCalled ? $lastValue + $incrementBy : $lastValue;
            $db->execute(
                'INSERT INTO world_reference_sequences (sequence_name, last_value, is_called, increment_by, restart_value) VALUES (?, ?, ?, ?, ?)',
                [$sequence, $lastValue, $isCalled, $incrementBy, $restartValue],
            );
        }
        foreach (['insert', 'update', 'delete'] as $operation) {
            $db->execute(
                'CREATE TRIGGER world_reference_sequences_' . $operation . '_guard BEFORE ' . strtoupper($operation)
                . ' ON world_reference_sequences FOR EACH STATEMENT EXECUTE FUNCTION world_reference_guard()',
            );
        }
        $db->execute('CREATE TRIGGER world_reference_sequences_truncate_guard BEFORE TRUNCATE ON world_reference_sequences FOR EACH STATEMENT EXECUTE FUNCTION world_reference_guard()');
        if ($this->restorationVariantUsesDirtyTracking()) {
            $db->execute('UPDATE world_dirty SET dirty = FALSE, updated_at = ? WHERE id = 1', [Inventory::FIXED_TIME]);
        }
        $connection['metrics']->phase = 'setup';
        MetricsRecorder::append($this->runtime, 'snapshot_creation', [
            'mechanism' => 'reference-tables',
            'durationMs' => $this->elapsed($start),
            'sqlCount' => $connection['metrics']->testSqlCount,
        ]);
    }

    private function clearMutableData(Database $db): void
    {
        $db->execute('TRUNCATE ' . implode(', ', self::MUTABLE_TABLES) . ' RESTART IDENTITY CASCADE');
    }

    /** @return array{db:Database,transactions:TransactionManager,metrics:SqlMetrics,pdo:PDO} */
    public function connection(bool $metered = true): array
    {
        $dsn = $this->targetDsn();
        $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
        $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
        $metrics = new SqlMetrics();
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $pdo = $metered
            ? new MeteredPdo($dsn, $user, $password, $options, $metrics)
            : new PDO($dsn, $user, $password, $options);
        if ((string) $this->runtime->data['strategy'] !== 'e3') {
            $pdo->exec('SET search_path TO ' . $this->runtime->data['schema']);
        }
        $db = new Database($pdo, observer: static function (\Kaly\Db\QueryEvent $event) use ($metrics): void {
            $metrics->observe($event);
        });
        return ['db' => $db, 'transactions' => new TransactionManager($db), 'metrics' => $metrics, 'pdo' => $pdo];
    }

    /** @return array{catalog:ProductCatalog,customers:CustomerRegistry,inventory:Inventory,orders:OrderService} */
    public function services(Database $db, TransactionManager $transactions): array
    {
        $boundary = new NestedTransactionBoundary($transactions);
        $inventory = new Inventory($db, $boundary);
        return [
            'catalog' => new ProductCatalog($db, $boundary),
            'customers' => new CustomerRegistry($db, $boundary),
            'inventory' => $inventory,
            'orders' => new OrderService($db, $boundary, $inventory),
        ];
    }

    private function seeder(Database $db, TransactionManager $transactions): WorldSeeder
    {
        $services = $this->services($db, $transactions);
        return new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']);
    }

    private function orders(Database $db, TransactionManager $transactions): OrderService
    {
        return $this->services($db, $transactions)['orders'];
    }

    private function acquireRestorationLock(Database $db): void
    {
        $db->execute('SELECT pg_advisory_xact_lock(hashtext(current_schema())::bigint)');
    }

    /** @return array{dirtyTracking:bool,verify:bool,truncate:bool} */
    private function restorationVariantConfig(): array
    {
        $variant = (string) ($this->runtime->data['restorationVariant'] ?? 'r0');
        return self::RESTORATION_VARIANTS[$variant] ?? self::RESTORATION_VARIANTS['r0'];
    }

    private function restorationVariantUsesDirtyTracking(): bool
    {
        return $this->restorationVariantConfig()['dirtyTracking'];
    }

    private function restorationVariantVerifies(): bool
    {
        return $this->restorationVariantConfig()['verify'];
    }

    private function restorationVariantUsesTruncate(): bool
    {
        return $this->restorationVariantConfig()['truncate'];
    }

    private function restorationMechanism(): string
    {
        return $this->restorationVariantUsesTruncate() ? 'truncate-insert-select' : 'delete-insert-select';
    }

    private function isDirty(Database $db): bool
    {
        try {
            $dirty = $db->fetchValue('SELECT dirty FROM world_dirty WHERE id = 1');
        } catch (Throwable $error) {
            throw new RuntimeException('Cannot establish dirty state; failing conservatively', 0, $error);
        }
        if (!is_bool($dirty)) {
            throw new RuntimeException('Dirty marker is missing or invalid; failing conservatively');
        }
        return $dirty;
    }

    private function restoreSequences(Database $db): void
    {
        $rows = $db->fetchAll('SELECT sequence_name, restart_value FROM world_reference_sequences');
        foreach ($rows as $row) {
            $sequence = (string) $row['sequence_name'];
            if (!preg_match('/^[a-z0-9_]+$/', $sequence)) {
                throw new RuntimeException('Invalid sequence name in reference state');
            }
            $db->execute('ALTER SEQUENCE ' . $sequence . ' RESTART WITH ' . (int) $row['restart_value']);
        }
    }

    private function assertMatchesReference(Database $db): void
    {
        foreach (self::MUTABLE_TABLES as $table) {
            $difference = (int) $db->fetchValue(
                'SELECT COUNT(*) FROM (
                    (SELECT * FROM ' . $table . ' EXCEPT SELECT * FROM ref_' . $table . ')
                    UNION ALL
                    (SELECT * FROM ref_' . $table . ' EXCEPT SELECT * FROM ' . $table . ')
                ) AS restoration_difference',
            );
            if ($difference !== 0) {
                throw new RuntimeException('Restoration content mismatch for ' . $table);
            }
        }
        $invalid = (int) $db->fetchValue('SELECT COUNT(*) FROM stock_levels WHERE reserved < 0 OR reserved > on_hand');
        if ($invalid !== 0) {
            throw new RuntimeException('Restoration violated stock invariants');
        }
    }

    private function hasDirtyInfrastructure(PDO $pdo): bool
    {
        $statement = $pdo->query("SELECT to_regclass('world_dirty') IS NOT NULL");
        if ($statement === false) {
            throw new RuntimeException('Cannot inspect dirty infrastructure');
        }
        return (bool) $statement->fetchColumn();
    }

    private function sequenceState(PDO $pdo): int
    {
        $statement = $pdo->query(
            "SELECT last_value FROM pg_sequences WHERE schemaname = current_schema() AND sequencename = 'customers_id_seq'",
        );
        if ($statement === false) {
            throw new RuntimeException('Cannot inspect sequence state');
        }
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? (int) $row['last_value'] : 0;
    }

    private function targetDsn(): string
    {
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        if ((string) $this->runtime->data['strategy'] === 'e3') {
            $database = (string) $this->runtime->data['database'];
            if (!str_contains($dsn, 'dbname=')) {
                throw new RuntimeException('HEAVY_WORLD_DSN must contain dbname for template cloning');
            }
            return preg_replace('/dbname=[^;]+/', 'dbname=' . $database, $dsn) ?? $dsn;
        }
        return $dsn;
    }

    private function adminPdo(): PDO
    {
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        return new PDO(
            $dsn,
            getenv('HEAVY_WORLD_USER') ?: 'heavy',
            getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    private function profileInstance(): WorldProfile
    {
        return self::profile((string) $this->runtime->data['profile']);
    }

    private function elapsed(float $start): float
    {
        return round((microtime(true) - $start) * 1000, 3);
    }
}
