<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

/**
 * Runtime lifecycle adapter. S1 rebuilds the application object graph for
 * every request even when the PHP worker process survives; S2/S3/S4 reuse one
 * graph and differ only in their cleanup/architecture contract.
 */
final class RuntimeHttpKernel
{
    private readonly RuntimeMetrics $metrics;
    private readonly string $workerBootId;
    private ?RuntimeApplication $application = null;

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
        $rebuild = $this->config->strategy === 's1' || $this->application === null;
        $bootDiff = null;
        if ($rebuild) {
            $beforeBoot = $input->diagnostics ? $this->metrics->export() : null;
            $this->application = new RuntimeApplication($this->config->export(), $this->metrics, $this->workerBootId);
            $bootDiff = $beforeBoot === null ? null : RuntimeMetrics::diff($beforeBoot, $this->metrics->export());
        }
        $result = $this->application->handle($input);
        if ($bootDiff !== null && $input->diagnostics) {
            $result['body']['applicationBoot'] = $bootDiff;
        }
        return $result;
    }

    public function metrics(): RuntimeMetrics
    {
        return $this->metrics;
    }
}
