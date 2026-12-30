<?php

declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

/**
 * Selection map for the validation economics experiment (workflow C).
 *
 * The application is small and its services are genuinely entangled, so the
 * honest maps widen quickly: order placement reads the catalog and reserves
 * inventory, cancellations release reservations, and catalog tests exercise
 * order placement. This widening is part of what the experiment measures —
 * it is not smoothed over.
 *
 * Fixture infrastructure and schema changes invalidate everything: the whole
 * suite depends on the reference world.
 */
return SelectionConfig::create()
    ->tests('tests/Integration')
    ->map('src/Domain/Inventory.php', 'tests/Integration/inventory.test.php')
    ->map('src/Domain/Inventory.php', 'tests/Integration/orders.test.php')
    ->map('src/Domain/OrderService.php', 'tests/Integration/orders.test.php')
    ->map('src/Domain/OrderService.php', 'tests/Integration/catalog.test.php')
    ->map('src/Domain/ProductCatalog.php', 'tests/Integration/catalog.test.php')
    ->map('src/Domain/ProductCatalog.php', 'tests/Integration/orders.test.php')
    ->map('src/Domain/ProductCatalog.php', 'tests/Integration/inventory.test.php')
    ->map('src/Domain/CustomerRegistry.php', 'tests/Integration/orders.test.php')
    ->map('src/RuntimeShift/TemplateRenderer.php', 'tests/Integration/presentation.test.php')
    ->invalidateOn('src/Infra')
    ->invalidateOn('fixtures')
    ->invalidateOn('schema.sql')
    ->invalidateOn('tests/resources.php');
