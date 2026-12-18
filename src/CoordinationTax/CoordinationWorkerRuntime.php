<?php

declare(strict_types=1);

namespace HeavyWorld\CoordinationTax;

use HeavyWorld\Domain\Inventory;
use HeavyWorld\Domain\OrderService;
use HeavyWorld\Infra\MeteredPdo;
use HeavyWorld\Infra\NestedTransactionBoundary;
use HeavyWorld\Infra\SqlMetrics;
use HeavyWorld\TransactionCost\NativeSqlTransactionBoundary;
use HeavyWorld\TransactionCost\ParticipatingTransactionBoundary;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;
use Kaly\Db\Database;
use Kaly\Db\QueryEvent;
use Kaly\Db\TransactionManager;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** @internal Runtime support for coordination-tax worker processes. */
final class CoordinationWorkerRuntime
{
    /** @param array<string,mixed> $configValues @return array<string,mixed> */
    public static function run(array $configValues): array
    {
        $config = CoordinationWorkerConfig::fromArray($configValues);
        $insideWorkMs = 0.0;
        [$db, $orders, $metrics, $recorder] = self::services(
            $config->schema,
            $config->variant,
            $config->workShape,
            $config->workMs,
            $insideWorkMs,
        );
        $pidStatement = $db->pdo()->query('SELECT pg_backend_pid()');
        if ($pidStatement === false) {
            throw new RuntimeException('Cannot read worker backend pid');
        }
        $backendPid = (int) $pidStatement->fetchColumn();
        file_put_contents($config->readyFile, json_encode(['backendPid' => $backendPid], JSON_THROW_ON_ERROR));
        self::waitForFile($config->startFile, 10.0);

        $operations = [];
        for ($operation = $config->workerId; $operation < $config->operationsTotal; $operation += $config->workers) {
            $operations[] = self::operation(
                $orders,
                $config->world,
                $config,
                $operation,
                $insideWorkMs,
            );
        }

        return [
            'backendPid' => $backendPid,
            'metrics' => $metrics->export(),
            'transactionTax' => $recorder->export(),
            'operations' => $operations,
        ];
    }

    /** @return array{Database,OrderService,CoordinationMetrics,TransactionTaxRecorder} */
    private static function services(
        string $schemaName,
        string $variant,
        string $workShape,
        float $workMs,
        float &$insideWorkMs,
    ): array {
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
        $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
        $sqlMetrics = new SqlMetrics();
        $recorder = new TransactionTaxRecorder();
        $pdo = new MeteredPdo($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION], $sqlMetrics);
        $pdo->setTransactionControlObserver($recorder);
        $pdo->exec('SET search_path TO ' . $schemaName);
        $metrics = new CoordinationMetrics();
        $db = new Database(
            $pdo,
            observer: static function (QueryEvent $event) use ($metrics, $workShape, $workMs, &$insideWorkMs): void {
                $metrics->observe($event);
                if ($workShape === 'inside' && $event->error === null && CoordinationMetrics::isCriticalStatement($event->sql)) {
                    $insideWorkMs += self::spinMs($workMs);
                }
            },
        );
        $transactions = new TransactionManager($db);
        $boundary = match ($variant) {
            't1' => new NestedTransactionBoundary($transactions, $recorder),
            't2' => new ParticipatingTransactionBoundary($transactions, $recorder),
            't3' => new NativeSqlTransactionBoundary($transactions, $recorder),
            default => throw new RuntimeException('Unknown transaction variant: ' . $variant),
        };
        $inventory = new Inventory($db, $boundary, $variant === 't3');
        return [$db, new OrderService($db, $boundary, $inventory), $metrics, $recorder];
    }

    /** @param array<array-key,mixed> $world @return array<string,mixed> */
    private static function operation(
        OrderService $orders,
        array $world,
        CoordinationWorkerConfig $config,
        int $operation,
        float &$insideWorkMs,
    ): array {
        $lines = self::operationLines($world, $config->distribution, $operation);
        $customerId = self::intWorldValue($world, 'customerFirstId') + ($operation % self::intWorldValue($world, 'customerCount'));
        $reference = $config->referencePrefix . 'w' . $config->workerId . '-op' . $operation;
        $operationStart = microtime(true);
        $outsideWorkMs = 0.0;
        $insideBefore = $insideWorkMs;
        $maxAttempts = $config->maxAttempts;
        $attempts = [];
        $successful = false;
        $failureKind = null;
        $sqlstate = null;
        $errorClass = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            if ($config->workShape === 'outside') {
                $outsideWorkMs += self::spinMs($config->workMs);
            }
            $attemptStart = microtime(true);
            try {
                $orders->placeOrder($reference, $customerId, $lines);
                $attemptMs = self::elapsed($attemptStart);
                $attempts[] = ['attempt' => $attempt, 'durationMs' => round($attemptMs, 3), 'outcome' => 'success'];
                $successful = true;
                break;
            } catch (Throwable $error) {
                $attemptMs = self::elapsed($attemptStart);
                $sqlstate = self::sqlstateOf($error);
                $errorClass = $error::class;
                $retryable = in_array($sqlstate, ['40P01', '40001'], true);
                $outcome = $retryable ? ($sqlstate === '40P01' ? 'deadlock' : 'serialization-failure') : 'failure';
                $attempts[] = [
                    'attempt' => $attempt,
                    'durationMs' => round($attemptMs, 3),
                    'outcome' => $outcome,
                    'sqlstate' => $sqlstate,
                ];
                if ($retryable && $attempt < $maxAttempts) {
                    continue;
                }
                $failureKind = $retryable
                    ? $outcome . ($maxAttempts > 1 ? '-exhausted' : '-not-retried')
                    : self::failureKind($error);
                break;
            }
        }

        $attemptDurations = array_map(static fn (array $attempt): float => (float) $attempt['durationMs'], $attempts);
        return [
            'operation' => $operation,
            'worker' => $config->workerId,
            'reference' => $reference,
            'lineCount' => count($lines),
            'quantity' => array_sum(array_map(static fn (array $line): int => (int) $line['quantity'], $lines)),
            'success' => $successful,
            'failureKind' => $failureKind,
            'errorClass' => $successful ? null : $errorClass,
            'sqlstate' => $successful ? null : $sqlstate,
            'attemptCount' => count($attempts),
            'retryCount' => max(0, count($attempts) - 1),
            'operationMs' => round(self::elapsed($operationStart), 3),
            'firstAttemptMs' => round($attemptDurations[0] ?? 0.0, 3),
            'transactionMsEstimate' => round(array_sum($attemptDurations), 3),
            'retryMs' => round(array_sum(array_slice($attemptDurations, 1)), 3),
            'outsideWorkMs' => round($outsideWorkMs, 3),
            'insideWorkMs' => round($insideWorkMs - $insideBefore, 3),
            'attempts' => $attempts,
        ];
    }

    /**
     * @param array<array-key,mixed> $world
     * @return list<array{productId:int,quantity:int,warehouseId:int}>
     */
    private static function operationLines(array $world, string $distribution, int $operation): array
    {
        $first = self::intWorldValue($world, 'productFirstId');
        $count = self::intWorldValue($world, 'productCount');
        $warehouseId = self::intWorldValue($world, 'warehouseId');
        if ($distribution === 'pair-hot') {
            $a = $first;
            $b = $first + 1;
            $ordered = $operation % 2 === 0 ? [$a, $b] : [$b, $a];
            return [
                ['productId' => $ordered[0], 'warehouseId' => $warehouseId, 'quantity' => 1],
                ['productId' => $ordered[1], 'warehouseId' => $warehouseId, 'quantity' => 1],
            ];
        }

        if ($distribution === 'hot') {
            $offset = 0;
        } elseif ($distribution === 'popular') {
            if ($operation % 10 < 8) {
                $offset = ($operation * 7) % min(2, $count);
            } else {
                $offset = ($operation * 11) % $count;
            }
        } elseif ($distribution === 'uniform') {
            $offset = $operation % $count;
        } else {
            throw new RuntimeException('Unknown coordination distribution: ' . $distribution);
        }

        return [[
            'productId' => $first + $offset,
            'warehouseId' => $warehouseId,
            'quantity' => 1,
        ]];
    }

    /** @param array<array-key,mixed> $world */
    private static function intWorldValue(array $world, string $key): int
    {
        $value = $world[$key] ?? null;
        if (!is_int($value)) {
            throw new RuntimeException('Coordination world metadata lacks integer field: ' . $key);
        }
        return $value;
    }

    private static function spinMs(float $milliseconds): float
    {
        if ($milliseconds <= 0.0) {
            return 0.0;
        }
        $start = (float) hrtime(true);
        $target = $start + ($milliseconds * 1_000_000.0);
        $value = 0;
        while ((float) hrtime(true) < $target) {
            $value = ($value * 31 + 17) % 1_000_003;
        }
        return ((float) hrtime(true) - $start) / 1_000_000.0 + (($value % 2) * 0.0);
    }

    private static function waitForFile(string $path, float $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (!is_file($path)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timed out waiting for worker start barrier');
            }
            usleep(1000);
        }
    }

    private static function sqlstateOf(Throwable $error): ?string
    {
        $current = $error;
        while (true) {
            if ($current instanceof PDOException) {
                if (is_array($current->errorInfo) && isset($current->errorInfo[0])) {
                    return (string) $current->errorInfo[0];
                }
                return $current->getCode() === '' ? null : (string) $current->getCode();
            }
            $previous = $current->getPrevious();
            if (!$previous instanceof Throwable) {
                return null;
            }
            $current = $previous;
        }
    }

    private static function failureKind(Throwable $error): string
    {
        if (str_contains(strtolower($error->getMessage()), 'insufficient available stock')) {
            return 'insufficient-stock';
        }
        return 'error';
    }

    private static function elapsed(float $start): float
    {
        return (microtime(true) - $start) * 1000.0;
    }
}
