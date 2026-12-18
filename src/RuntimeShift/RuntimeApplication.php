<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

use Kaly\Db\Database;
use RuntimeException;
use Throwable;

final class RuntimeApplication
{
    private static int $nextApplicationId = 1;

    private readonly int $applicationId;
    private readonly RuntimeRequestScope $persistentScope;
    private readonly CallbackRetainer $callbackRetainer;
    private readonly ControlledResetService $controlledReset;
    private readonly ResetCoordinator $resetCoordinator;
    private readonly RuntimeDatabase $database;
    private readonly RuntimeServiceGraph $serviceGraph;
    private readonly TemplateRenderer $renderer;
    private bool $unsafe = false;

    /**
     * @param array{strategy:string,dsn:string,user:string,password:string,schema:string,persistentPdo?:bool} $config
     */
    public function __construct(
        private readonly array $config,
        private readonly RuntimeMetrics $metrics,
        private readonly string $workerBootId,
        ?RuntimeDatabase $database = null,
    ) {
        $this->applicationId = self::$nextApplicationId++;
        $metrics->applicationBuilds++;
        $buildStarted = hrtime(true);
        $this->persistentScope = new RuntimeRequestScope();
        $this->callbackRetainer = new CallbackRetainer();
        $this->controlledReset = new ControlledResetService();
        $this->resetCoordinator = new ResetCoordinator();
        $this->database = $database ?? new RuntimeDatabase($config['dsn'], $config['user'], $config['password'], $config['schema'], $metrics, $config['persistentPdo'] ?? false);
        $this->serviceGraph = new RuntimeServiceGraph($metrics);
        $this->renderer = new TemplateRenderer();

        // Explicit minimal lifecycle registration. The same object is
        // registered under two identifiers to enforce object-level
        // deduplication rather than identifier-based double resets.
        $this->resetCoordinator->add('requestScope', $this->persistentScope);
        $this->resetCoordinator->add('scope.alias', $this->persistentScope);
        $this->resetCoordinator->add('callbacks', $this->callbackRetainer);
        $this->resetCoordinator->add('database', $this->database);
        $this->resetCoordinator->add('controlled', $this->controlledReset);
        $this->resetCoordinator->addLazy('lazyProbe', fn(): ResetInterface => new ControlledResetService());
        $metrics->containerBuilds++;
        $metrics->servicesRebuilt += 7;
        $metrics->recordPhase('applicationBuild', ((float) hrtime(true) - $buildStarted) / 1e6);
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public function handle(RuntimeInput $input): array
    {
        $requestStarted = hrtime(true);
        $before = $input->diagnostics ? $this->metrics->export() : [];
        $strategy = $this->config['strategy'];
        $scope = $strategy === 's4' ? new RuntimeRequestScope() : $this->persistentScope;
        if ($strategy === 's4') {
            $this->metrics->temporaryAllocations++;
        }
        if ($this->unsafe || $this->resetCoordinator->unsafe()) {
            return $this->response(503, $input, $scope, [
                'error' => 'worker marked unsafe after reset failure',
                'workerReuseAllowed' => false,
            ], $before, $requestStarted);
        }

        $scope->begin($input->user, $input->organization);
        if ($strategy === 's2' || $strategy === 's3' || $strategy === 's6') {
            StaticStateProbe::captureUser($input->user);
        }
        $capturedUser = $input->user;
        if ($strategy === 's2' || $strategy === 's3' || $strategy === 's6') {
            $this->callbackRetainer->register(static function () use ($capturedUser, $scope): string {
                return $capturedUser . '@' . (string) $scope->organization;
            });
        }
        if ($input->resetFailure) {
            $this->controlledReset->failNext();
        }

        $status = 200;
        $payload = [];
        $failure = null;
        try {
            $payload = $this->dispatch($input, $scope);
        } catch (Throwable $throwable) {
            $status = 500;
            $failure = $throwable;
            $payload['error'] = $throwable->getMessage();
        }

        // Probe observations are captured before cleanup only when diagnostics
        // are enabled: they describe what the business cycle actually saw,
        // while reset metadata describes what was removed before the next cycle.
        $snapshot = [];
        $staticStateBeforeReset = [];
        $retainedCallbacksBeforeReset = 0;
        $reset = [];
        if ($input->diagnostics) {
            $snapshot = $scope->snapshot();
            $staticStateBeforeReset = StaticStateProbe::snapshot();
            $retainedCallbacksBeforeReset = $this->callbackRetainer->retainedCount();
            $reset = [
                'attempted' => false,
                'failed' => false,
                'services' => [],
                'lazyProbeRealized' => $this->resetCoordinator->lazyRealized('lazyProbe'),
                'staticStateReset' => false,
            ];
        }
        if ($strategy === 's5') {
            // S5 deliberately rebuilds the disposable application objects,
            // but its injected database connection is worker-lifetime state.
            // That resource therefore keeps its own explicit cleanup boundary
            // even though the rest of the graph does not need reset.
            if ($input->diagnostics) {
                $reset['attempted'] = true;
            }
            $resetStarted = hrtime(true);
            try {
                $this->database->reset();
                if ($input->diagnostics) {
                    $reset['services'] = ['database'];
                }
                $this->metrics->resets++;
                $this->metrics->servicesReset++;
            } catch (Throwable $throwable) {
                if ($input->diagnostics) {
                    $reset['failed'] = true;
                }
                $this->unsafe = true;
                $this->metrics->resetFailures++;
                $status = 503;
                $payload['error'] = $throwable->getMessage();
            } finally {
                $this->metrics->recordPhase('reset', ((float) hrtime(true) - $resetStarted) / 1e6);
            }
        } elseif ($strategy === 's3' || $strategy === 's6') {
            if ($input->diagnostics) {
                $reset['attempted'] = true;
            }
            $resetStarted = hrtime(true);
            try {
                $resetServices = $this->resetCoordinator->reset();
                StaticStateProbe::reset();
                if ($strategy === 's6') {
                    $this->database->rotateConnection();
                }
                if ($input->diagnostics) {
                    $reset['services'] = $resetServices;
                    $reset['staticStateReset'] = true;
                }
                $this->metrics->resets++;
                $this->metrics->servicesReset += count(array_unique($resetServices));
            } catch (Throwable $throwable) {
                if ($input->diagnostics) {
                    $reset['failed'] = true;
                }
                $this->unsafe = true;
                $this->metrics->resetFailures++;
                $status = 503;
                $payload['error'] = $throwable->getMessage();
            } finally {
                $this->metrics->recordPhase('reset', ((float) hrtime(true) - $resetStarted) / 1e6);
            }
        }

        $payload['workload'] = $input->workload;
        if ($input->diagnostics) {
            $payload += [
                'requestedIdentity' => ['user' => $input->user, 'organization' => $input->organization],
                'observedIdentity' => ['user' => $snapshot['user'], 'organization' => $snapshot['organization']],
                'permissionOrder.read' => $snapshot['permissions']['order.read'] ?? null,
                'cache' => $snapshot['cache'],
                'eventCount' => $snapshot['eventCount'],
                'retainedCallbacksBeforeReset' => $retainedCallbacksBeforeReset,
                'retainedCallbacksAfterReset' => $this->callbackRetainer->retainedCount(),
                'staticStateBeforeReset' => $staticStateBeforeReset,
                'staticState' => StaticStateProbe::snapshot(),
                'transactionOpenAtEnd' => $this->database->transactionOpen(),
                'reset' => $reset,
                'workerReuseAllowed' => $this->workerReuseAllowed(),
            ];
        }
        if ($failure !== null) {
            $payload['exceptionClass'] = $failure::class;
        }

        return $this->response($status, $input, $scope, $payload, $before, $requestStarted);
    }

    public function workerReuseAllowed(): bool
    {
        return !$this->unsafe && !$this->resetCoordinator->unsafe();
    }

    /** @return array<string,mixed> */
    private function dispatch(RuntimeInput $input, RuntimeRequestScope $scope): array
    {
        $scope->emit('request.started:' . $input->sequence);
        $permission = $scope->can('order.read', $input->organization);
        $scope->cacheRemember('catalog.banner', 'banner-for-' . $input->user . '@' . $input->organization);
        $scope->allocateTemporary((object) ['sequence' => $input->sequence, 'user' => $input->user]);
        $this->metrics->temporaryAllocations++;

        return match ($input->workload) {
            'w0' => [
                'message' => 'ok',
                'permissionObservedDuringWork' => $permission,
            ],
            'w1' => $this->metrics->measure('workload', fn(): array => [
                'graphChecksum' => $this->serviceGraph->checksum(),
                'graphNodes' => $this->serviceGraph->nodeCount(),
                'permissionObservedDuringWork' => $permission,
            ]),
            'w2' => $this->metrics->measure('workload', fn(): array => [
                'products' => $this->database->products(5),
                'permissionObservedDuringWork' => $permission,
            ]),
            'w3' => $this->metrics->measure('workload', function () use ($input): array {
                $reference = 'rs-' . ($input->requestId !== '' ? $input->requestId : bin2hex(random_bytes(4)));
                $result = [
                    'orderId' => $this->database->writeSyntheticOrder(
                        $reference,
                        $input->user,
                        $input->organization,
                        false,
                    ),
                ];
                if ($input->stateCounts) {
                    $result['state'] = $this->database->stateCounts();
                }
                return $result;
            }),
            'w4' => $this->metrics->measure('workload', function () use ($scope): array {
                $html = $this->renderer->renderCatalog($this->database->products(5), (string) $scope->user, (string) $scope->organization);
                return ['htmlHash' => hash('sha256', $html), 'htmlBytes' => strlen($html)];
            }),
            'w5' => $this->metrics->measure('workload', fn(): array => $this->failingMutation($input)),
            'w6' => $this->metrics->measure('workload', fn(): array => [
                'backendPid' => $this->database->backendPid(),
                'permissionObservedDuringWork' => $permission,
            ]),
            default => throw new RuntimeException('Unknown workload: ' . $input->workload),
        };
    }

    /** @return array<string,mixed> */
    private function failingMutation(RuntimeInput $input): array
    {
        $reference = 'rs-fail-' . ($input->requestId !== '' ? $input->requestId : bin2hex(random_bytes(4)));
        if ($this->config['strategy'] === 's2') {
            // Negative control for transaction lifetime: the defective path
            // writes inside a transaction and neither commits nor rolls back
            // before escaping. Only an explicit lifecycle cleanup can recover.
            $db = $this->database->database();
            $pdo = $db->pdo();
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $this->metrics->transactionControlStatements++;
            }
            $db->execute(
                'INSERT INTO rs_orders (reference, username, organization, status, total_minor, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$reference, $input->user, $input->organization, 'pending', 1234, '2026-01-01 00:00:00+00'],
            );
            throw new RuntimeException('Synthetic business failure with unfinished transaction');
        }

        $this->database->writeSyntheticOrder($reference, $input->user, $input->organization, true);
        throw new RuntimeException('Unreachable synthetic failure');
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $before
     * @return array{status:int,body:array<string,mixed>}
     */
    private function response(
        int $status,
        RuntimeInput $input,
        RuntimeRequestScope $scope,
        array $payload,
        array $before,
        float $requestStarted,
    ): array {
        $durationMs = ((float) hrtime(true) - $requestStarted) / 1e6;
        $this->metrics->recordPhase('request', $durationMs);
        $payload['worker'] = [
            'pid' => getmypid(),
            'bootId' => $this->workerBootId,
            'applicationId' => $this->applicationId,
            'strategy' => $this->config['strategy'],
        ];
        $payload['timingMs'] = round($durationMs, 4);
        if ($input->diagnostics) {
            $after = $this->metrics->export();
            $payload['runtimeConfiguration'] = [
                'phpVersion' => PHP_VERSION,
                'opcacheEnable' => ini_get('opcache.enable'),
                'opcacheEnableCli' => ini_get('opcache.enable_cli'),
                'opcacheJit' => ini_get('opcache.jit'),
                'zendAssertions' => ini_get('zend.assertions'),
                'opcacheStatusAvailable' => function_exists('opcache_get_status') && is_array(opcache_get_status(false)),
            ];
            $payload['memory'] = [
                'phpUsageBytes' => memory_get_usage(true),
                'phpUsedBytes' => memory_get_usage(),
                'phpPeakBytes' => memory_get_peak_usage(true),
                'rssBytes' => self::residentMemoryBytes(),
            ];
            $payload['metricsDelta'] = RuntimeMetrics::diff($before, $after);
            $payload['metricsCumulative'] = $after;
        }
        return ['status' => $status, 'body' => $payload];
    }

    private static function residentMemoryBytes(): ?int
    {
        $statm = @file_get_contents('/proc/self/statm');
        if (!is_string($statm)) {
            return null;
        }
        $parts = preg_split('/\s+/', trim($statm));
        if (!is_array($parts) || !isset($parts[1]) || !is_numeric($parts[1])) {
            return null;
        }
        return (int) $parts[1] * 4096;
    }
}
