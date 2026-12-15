<?php

declare(strict_types=1);

use HeavyWorld\Infra\SharedWorld;
use Kaly\Tests\Resource\ResourceDefinitions;

/**
 * Static regression probe: this file is analyzed but never executed.
 * If the lifecycle rule stops recognizing the intentionally wrong Scope::Test
 * placement, Mago reports this expectation as unfulfilled.
 */
ResourceDefinitions::create()->factory(
    SharedWorld::class,
    static function (SharedWorld $world): SharedWorld {
        /** @mago-expect analysis:kaly/fixture-scope — intentional static prevention probe. */
        SharedWorld::seeder($world->schema)->seed($world->profile);
        return $world;
    },
);
