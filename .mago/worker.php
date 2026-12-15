<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    analyzerPlugins: [
        new Kaly\Mago\Lifecycle\FixtureScopeRule(
            sharedFixtureMethods: [HeavyWorld\Fixtures\WorldSeeder::class . '::seed'],
        ),
    ],
)))->run();
