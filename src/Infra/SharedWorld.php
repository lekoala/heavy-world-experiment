<?php

declare(strict_types=1);

namespace HeavyWorld\Infra;

use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use Kaly\Tests\Resource\WorkerContext;

final class SharedWorld
{
    private function __construct(
        public readonly WorldSchema $schema,
        public readonly WorldProfile $profile,
        public readonly string $strategy,
        private readonly WorkerContext $context,
    ) {}

    public static function prepare(WorldSchema $schema, WorkerContext $context): self
    {
        $strategy = getenv('HEAVY_WORLD_STRATEGY') ?: 'c';
        if (!in_array($strategy, ['a', 'b', 'c'], true)) {
            throw new \RuntimeException('HEAVY_WORLD_STRATEGY must be a, b or c');
        }
        $profile = WorldProfile::fromEnvironment();
        $world = new self($schema, $profile, $strategy, $context);

        $referenceArtifact = getenv('HEAVY_WORLD_REFERENCE_ARTIFACT_SCHEMA');
        if (is_string($referenceArtifact) && $referenceArtifact !== '') {
            if ($strategy !== 'c') {
                throw new \RuntimeException('Reference artifact restoration requires HEAVY_WORLD_STRATEGY=c');
            }
            $schema->transactions->begin();
            try {
                ReferenceArtifactRestore::restore($schema, $referenceArtifact);
            } catch (\Throwable $error) {
                $schema->transactions->rollBack();
                throw $error;
            }
        } elseif ($strategy === 'b') {
            $world->seed();
        } elseif ($strategy === 'c') {
            $schema->transactions->begin();
            try {
                $world->seed();
            } catch (\Throwable $error) {
                $schema->transactions->rollBack();
                throw $error;
            }
        }

        return $world;
    }

    public function seed(): void
    {
        $metrics = $this->schema->metrics;
        $metrics->worldBuildCount++;
        $previous = $metrics->phase;
        $metrics->phase = 'seed';
        try {
            self::seeder($this->schema)->seed($this->profile);
        } finally {
            $metrics->phase = $previous;
        }
    }

    public static function seeder(WorldSchema $schema): WorldSeeder
    {
        $boundary = new NestedTransactionBoundary($schema->transactions);
        $inventory = new \HeavyWorld\Domain\Inventory($schema->db, $boundary);
        return new WorldSeeder(
            new \HeavyWorld\Domain\ProductCatalog($schema->db, $boundary),
            new \HeavyWorld\Domain\CustomerRegistry($schema->db, $boundary),
            $inventory,
            new \HeavyWorld\Domain\OrderService($schema->db, $boundary, $inventory),
        );
    }

    public function release(): void
    {
        $error = null;
        try {
            if ($this->strategy === 'c' && $this->schema->transactions->depth() === 1) {
                $this->schema->transactions->rollBack();
            }
        } catch (\Throwable $failure) {
            $error = $failure;
        }

        $directory = getcwd() . '/benchmarks/results/raw';
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create metrics directory');
        }
        $payload = $this->schema->metrics->export() + [
            'strategy' => $this->strategy,
            'profile' => $this->profile->name,
            'worker' => $this->context->id,
            'run' => $this->context->run->id,
        ];
        file_put_contents(
            $directory . '/heavy-world-' . $this->context->run->id . '-w' . $this->context->id . '.json',
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
        );
        if ($error !== null) {
            throw $error;
        }
    }
}
