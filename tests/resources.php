<?php

declare(strict_types=1);

use HeavyWorld\Infra\CommittedWorld;
use HeavyWorld\Infra\SharedWorld;
use HeavyWorld\Infra\WorldCase;
use HeavyWorld\Infra\WorldSchema;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;

return ResourceDefinitions::create()
    ->factory(
        WorldSchema::class,
        static fn (WorkerContext $context): WorldSchema => WorldSchema::prepare($context),
        static fn (WorldSchema $schema) => $schema->drop(),
        Scope::Worker,
    )
    ->factory(
        SharedWorld::class,
        static fn (WorldSchema $schema, WorkerContext $context): SharedWorld => SharedWorld::prepare($schema, $context),
        static fn (SharedWorld $world) => $world->release(),
        Scope::Worker,
    )
    ->factory(
        CommittedWorld::class,
        static fn (WorkerContext $context): CommittedWorld => CommittedWorld::prepare($context),
        static fn (CommittedWorld $world) => $world->release(),
        Scope::Worker,
    )
    ->factory(
        WorldCase::class,
        static fn (SharedWorld $world): WorldCase => WorldCase::open($world),
        static fn (WorldCase $case) => $case->close(),
    );
