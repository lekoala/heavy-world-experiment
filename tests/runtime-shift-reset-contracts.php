<?php

declare(strict_types=1);

use HeavyWorld\RuntimeShift\ControlledResetService;
use HeavyWorld\RuntimeShift\ResetCoordinator;
use HeavyWorld\RuntimeShift\RuntimeDatabase;
use HeavyWorld\RuntimeShift\RuntimeMetrics;
use HeavyWorld\RuntimeShift\RuntimeRequestScope;

require dirname(__DIR__) . '/vendor/autoload.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

// A successful reset removes temporary cycle state while the object remains usable.
$scope = new RuntimeRequestScope();
$scope->begin('user-a', 'org-a');
$scope->cacheRemember('k', 'v');
$scope->emit('event');
$scope->reset();
$snapshot = $scope->snapshot();
$assert($snapshot['user'] === null && $snapshot['cache'] === [] && $snapshot['eventCount'] === 0, 'reset did not remove cycle state');
$scope->begin('user-b', 'org-b');
$assert($scope->snapshot()['user'] === 'user-b', 'object is not reusable after reset');

// Reset is idempotent.
$scope->reset();
$scope->reset();
$assert($scope->snapshot()['user'] === null, 'double reset is not idempotent');

// One object registered under several identifiers is reset once per cycle.
$controlled = new ControlledResetService();
$coordinator = new ResetCoordinator();
$coordinator->add('first', $controlled);
$coordinator->add('second', $controlled);
$reset = $coordinator->reset();
$assert($controlled->resetCount === 1, 'shared object was reset more than once');
$assert(count($reset) === 1, 'reset report did not deduplicate aliases');

// A lazy service never instantiated is not instantiated merely to reset it.
$lazyCreated = false;
$coordinator = new ResetCoordinator();
$coordinator->addLazy('lazy', function () use (&$lazyCreated): ControlledResetService {
    $lazyCreated = true;
    return new ControlledResetService();
});
$coordinator->reset();
$assert(!$lazyCreated && !$coordinator->lazyRealized('lazy'), 'reset instantiated an unused lazy service');
$lazy = $coordinator->realizeLazy('lazy');
$assert($lazyCreated && $coordinator->lazyRealized('lazy'), 'explicit lazy realization failed');
$coordinator->reset();
$assert($lazy instanceof ControlledResetService && $lazy->resetCount === 1, 'realized lazy service was not reset');

// A business exception does not waive cleanup: the reset still runs in the
// equivalent of a finally boundary.
$controlled = new ControlledResetService();
$coordinator = new ResetCoordinator();
$coordinator->add('controlled', $controlled);
try {
    throw new RuntimeException('business failure');
} catch (RuntimeException) {
    $coordinator->reset();
}
$assert($controlled->resetCount === 1, 'business exception prevented reset');

// A failed reset forbids presumed-safe worker reuse and stays latched.
$failing = new ControlledResetService();
$failing->failNext();
$coordinator = new ResetCoordinator();
$coordinator->add('failing', $failing);
$failed = false;
try {
    $coordinator->reset();
} catch (RuntimeException) {
    $failed = true;
}
$assert($failed && $coordinator->unsafe(), 'reset failure did not mark worker unsafe');
$latched = false;
try {
    $coordinator->reset();
} catch (RuntimeException) {
    $latched = true;
}
$assert($latched, 'unsafe worker could be reused after reset failure');

// Database reset owns interrupted transactions without committing their work.
$metrics = new RuntimeMetrics();
$database = new RuntimeDatabase(
    getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
    getenv('HEAVY_WORLD_USER') ?: 'heavy',
    getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
    'runtime_shift',
    $metrics,
);
$pdo = $database->database()->pdo();
$pdo->beginTransaction();
$pdo->exec("INSERT INTO rs_orders (reference, username, organization, status, total_minor, created_at) VALUES ('reset-contract-interrupted', 'u', 'o', 'pending', 1, '2026-01-01 00:00:00+00')");
$database->reset();
$assert(!$pdo->inTransaction(), 'interrupted transaction was not rolled back by reset');
$assert($metrics->rollbackRecoveries === 1, 'rollback recovery was not structurally counted');
$assert((int) $database->database()->fetchValue("SELECT count(*) FROM rs_orders WHERE reference = 'reset-contract-interrupted'") === 0, 'interrupted transaction leaked committed work');

// A connection that was never established must not be established merely to
// reset it. Once a live connection fails, the reset failure is allowed to
// propagate so the worker is marked unsafe instead of presumed reusable.
$failedConnection = new RuntimeDatabase(
    'pgsql:host=127.0.0.1;port=55999;dbname=heavy_world_test;connect_timeout=1',
    'heavy',
    'heavy',
    'runtime_shift',
    new RuntimeMetrics(),
);
$connectionFailed = false;
try {
    $failedConnection->products(1);
} catch (Throwable) {
    $connectionFailed = true;
}
$assert($connectionFailed, 'unavailable connection did not fail');
$failedConnection->reset();

echo "runtime-shift reset contracts passed\n";
