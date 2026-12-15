<?php

declare(strict_types=1);

use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Infra\SharedWorld;
use HeavyWorld\Infra\WorldSchema;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\WorkerContext;

require dirname(__DIR__) . '/vendor/autoload.php';

$failures = [];

function checkFailureInvariant(array &$failures, string $name, bool $condition): void
{
    if ($condition) {
        echo "PASS  {$name}\n";
        return;
    }
    $failures[] = $name;
    echo "FAIL  {$name}\n";
}

function failureContext(): WorkerContext
{
    return new WorkerContext(new RunContext(bin2hex(random_bytes(8)), 'failure-matrix', 1), 1, (int) getmypid());
}

// Setup failure: a duplicate schema creation must fail without damaging the existing schema.
$schema = WorldSchema::prepareNamed(failureContext(), 'dup');
try {
    // Create the collision explicitly through PostgreSQL.
    $schema->independentConnection()->exec('CREATE SCHEMA ' . $schema->schema);
    checkFailureInvariant($failures, 'setup failure surfaces duplicate schema creation', false);
} catch (Throwable) {
    $schema->db->execute('SELECT 1');
    checkFailureInvariant($failures, 'setup failure surfaces duplicate schema creation', true);
} finally {
    $schema->drop();
}
// Seed failure: a missing table inside the outer transaction rolls back without partial committed data.
$schema = WorldSchema::prepareNamed(failureContext(), 'seedfail');
$profile = WorldProfile::probe();
$schema->transactions->begin();
$schema->db->execute('DROP TABLE categories CASCADE');
try {
    SharedWorld::seeder($schema)->seed($profile);
    checkFailureInvariant($failures, 'seed failure rejects the broken world', false);
} catch (Throwable) {
    $schema->transactions->rollBack();
    $categories = (int) $schema->db->fetchValue('SELECT COUNT(*) FROM categories');
    $products = (int) $schema->db->fetchValue('SELECT COUNT(*) FROM products');
    checkFailureInvariant($failures, 'seed failure rolls back without partial rows', $categories === 0 && $products === 0);
}
$schema->drop();

// Duplicate seed failure: the second construction fails and the outer rollback removes all rows.
$schema = WorldSchema::prepareNamed(failureContext(), 'dupseed');
$schema->transactions->begin();
try {
    SharedWorld::seeder($schema)->seed($profile);
    SharedWorld::seeder($schema)->seed($profile);
    checkFailureInvariant($failures, 'duplicate seed fails deterministically', false);
} catch (Throwable) {
    $schema->transactions->rollBack();
    checkFailureInvariant($failures, 'duplicate seed rollback leaves no committed rows', (int) $schema->db->fetchValue('SELECT COUNT(*) FROM categories') === 0);
}
$schema->drop();

// Case rollback: a SQL error in a nested case is recoverable and preserves the shared rows.
$schema = WorldSchema::prepareNamed(failureContext(), 'casefail');
$schema->transactions->begin();
SharedWorld::seeder($schema)->seed($profile);
$schema->transactions->createSavepoint('case');
try {
    $schema->db->execute('INSERT INTO categories (code, name) VALUES (?, ?)', ['cat-0000', 'duplicate']);
    checkFailureInvariant($failures, 'case SQL violation surfaces', false);
} catch (Throwable) {
    $schema->transactions->rollbackToSavepoint('case');
    $schema->transactions->releaseSavepoint('case');
    $usable = (int) $schema->db->fetchValue('SELECT COUNT(*) FROM categories') === $profile->categories;
    checkFailureInvariant($failures, 'case SQL violation is recoverable', $usable);
}
$schema->transactions->rollBack();
$schema->drop();

// Teardown failure: closing the same case scope twice is explicit and does not poison the outer transaction.
$schema = WorldSchema::prepareNamed(failureContext(), 'closefail');
$schema->transactions->begin();
$schema->transactions->createSavepoint('case');
$schema->transactions->rollbackToSavepoint('case');
$schema->transactions->releaseSavepoint('case');
try {
    $schema->transactions->rollbackToSavepoint('case');
    checkFailureInvariant($failures, 'double case teardown is rejected', false);
} catch (LogicException) {
    checkFailureInvariant($failures, 'double case teardown is rejected', (int) $schema->db->fetchValue('SELECT 1') === 1);
}
$schema->transactions->rollBack();
$schema->drop();

// Final cleanup failure: a broken admin transaction makes DROP SCHEMA fail, then explicit recovery permits cleanup.
$schema = WorldSchema::prepareNamed(failureContext(), 'dropfail');
$admin = $schema->independentConnection();
$admin->beginTransaction();
try {
    $admin->exec('SELECT * FROM missing_failure_matrix_table');
} catch (Throwable) {
}
try {
    $schema->drop();
    checkFailureInvariant($failures, 'final cleanup failure surfaces', false);
} catch (Throwable) {
    checkFailureInvariant($failures, 'final cleanup failure surfaces', true);
}
$admin->rollBack();
$schema->drop();

if ($failures !== []) {
    fwrite(STDERR, 'Failure matrix failed: ' . implode(', ', $failures) . "\n");
    exit(1);
}

echo "Failure matrix passed\n";
