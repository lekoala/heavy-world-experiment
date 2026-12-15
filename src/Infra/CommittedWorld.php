<?php

declare(strict_types=1);

namespace HeavyWorld\Infra;

use HeavyWorld\Fixtures\WorldProfile;
use Kaly\Tests\Resource\WorkerContext;

final class CommittedWorld
{
    private function __construct(
        public readonly WorldSchema $schema,
        public readonly WorldProfile $profile,
    ) {}

    public static function prepare(WorkerContext $context): self
    {
        $schema = WorldSchema::prepareNamed($context, 'committed');
        $profile = WorldProfile::fromEnvironment();
        $schema->transactions->begin();
        try {
            SharedWorld::seeder($schema)->seed($profile);
            $schema->transactions->commit();
        } catch (\Throwable $error) {
            $schema->transactions->rollBack();
            $schema->drop();
            throw $error;
        }
        $schema->independentConnection()->exec('SET search_path TO ' . $schema->schema);

        return new self($schema, $profile);
    }

    public function release(): void
    {
        $this->schema->drop();
    }
}
