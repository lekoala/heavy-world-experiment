<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

/**
 * Runtime lifecycle adapter. S1 rebuilds the application object graph for
 * every request even when the PHP worker process survives; S2/S3/S4 reuse one
 * graph and differ only in their cleanup/architecture contract. S5 rebuilds
 * the application while retaining one worker-level database resource; S6
 * retains the application while rotating the connection resource.
 */
final class RuntimeHttpKernel
{
    private readonly RuntimeMetrics $metrics;
    private readonly string $workerBootId;
    private ?RuntimeApplication $application = null;
    private ?RuntimeDatabase $workerDatabase = null;
    private bool $workerResourceUnsafe = false;

    public function __construct(
        private readonly RuntimeConfig $config,
    ) {
        $this->metrics = new RuntimeMetrics();
        $this->workerBootId = bin2hex(random_bytes(8));
    }

    /** @param array<string,mixed> $query @return array{status:int,body:array<string,mixed>} */
    public function handleQuery(array $query): array
    {
        $input = RuntimeInput::fromQuery($query);
        if ($this->workerResourceUnsafe) {
            return ['status' => 503, 'body' => [
                'error' => 'worker marked unsafe after resource cleanup failure',
                'workerReuseAllowed' => false,
            ]];
        }
        $rebuild = in_array($this->config->strategy, ['s1', 's5'], true) || $this->application === null;
        $bootDiff = null;
        if ($rebuild) {
            $beforeBoot = $input->diagnostics ? $this->metrics->export() : null;
            $database = null;
            if ($this->config->strategy === 's5') {
                $this->workerDatabase ??= new RuntimeDatabase(
                    $this->config->dsn,
                    $this->config->user,
                    $this->config->password,
                    $this->config->schema,
                    $this->metrics,
                    $this->config->persistentPdo,
                );
                $database = $this->workerDatabase;
            }
            $this->application = new RuntimeApplication($this->config->export(), $this->metrics, $this->workerBootId, $database);
            $bootDiff = $beforeBoot === null ? null : RuntimeMetrics::diff($beforeBoot, $this->metrics->export());
        }
        $result = $this->application->handle($input);
        if (!$this->application->workerReuseAllowed()) {
            // S5 rebuilds the application object on the next request, so the
            // unsafe latch must also survive at the kernel/resource level.
            $this->workerResourceUnsafe = true;
        }
        if ($bootDiff !== null && $input->diagnostics) {
            $result['body']['applicationBoot'] = $bootDiff;
        }
        return $result;
    }

    public function workerReuseAllowed(): bool
    {
        return !$this->workerResourceUnsafe && ($this->application?->workerReuseAllowed() ?? true);
    }

    public function metrics(): RuntimeMetrics
    {
        return $this->metrics;
    }
}
