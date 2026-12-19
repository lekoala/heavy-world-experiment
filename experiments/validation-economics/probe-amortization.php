<?php

declare(strict_types=1);

/**
 * Workflow D core experiment: preparation amortization at constant code revision.
 *
 * Hypothesis (reviewer formulation): several validation probes on the same code
 * revision can amortize expensive preparation without weakening isolation.
 *
 * Three arms, same probes, same verified initial state:
 *
 *   independent — one PHP process per probe; each process pays the full
 *                 preparation (schema prepare + world seeding) and teardown.
 *                 Models validation invocations that cannot share a process:
 *                 the safe default between code revisions.
 *
 *   phpunit     — the same probes expressed as PHPUnit test methods in one
 *                 generated temporary test file, executed in a single process
 *                 by the reasonably optimized baseline (shared world, per-test
 *                 isolation). The probe file is a validation artifact that must
 *                 be written and later removed: its line count measures test debt.
 *
 *   runtime     — one PHP process, one Kaly Runtime invocation acquiring the
 *                 worker-scoped SharedWorld once, then probing repeatedly with
 *                 WorldCase::open()/close() per probe (documented manual case
 *                 cycling, same isolation semantics as the test suite).
 *                 NOTE: Runtime::invoke() creates a fresh worker per call in
 *                 kaly-tests 0.16, so naive per-probe invoke() would not amortize
 *                 anything; amortization is only reachable by manual case cycling
 *                 inside a single invocation. That API friction is a finding.
 *
 * Isolation verification: every probe asserts the same initial world state
 * before acting. Failure-injection mode corrupts state mid-probe then throws;
 * subsequent probes must still observe the initial state — in every arm.
 *
 * Modes:
 *   orchestrate <profile> <repeats>   run the full experiment, write artifact
 *   independent-probe <type> <variant> [fail]   single-probe child process
 *   runtime-arm <n> [failAt]          runtime arm child process, prints JSON
 */

use HeavyWorld\Infra\SharedWorld;
use HeavyWorld\Infra\WorldCase;
use HeavyWorld\Infra\WorldSchema;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\WorkerContext;
use Kaly\Tests\Runtime;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final class IsolationViolation extends RuntimeException {}

/**
 * Realistic agent probes, parameterized with varying arguments. Every probe
 * first verifies the initial state contract, then exercises one business
 * behavior against real services.
 *
 * @return array<string, Closure(WorldCase, int): string>
 */
function veProbes(): array
{
    return [
        'stock-available' => static function (WorldCase $case, int $variant): string {
            veAssertInitialState($case);
            $sku = sprintf('sku-%05d', 2 + ($variant % 8));
            $row = $case->db->fetchOne(
                'SELECT sl.on_hand, sl.reserved FROM stock_levels sl
                 JOIN products p ON p.id = sl.product_id JOIN warehouses w ON w.id = sl.warehouse_id
                 WHERE p.sku = ? AND w.code = ?',
                [$sku, 'wh-00'],
            );
            if ($row === null) {
                throw new RuntimeException("no stock row for {$sku}");
            }
            return "stock {$sku} on_hand={$row['on_hand']}";
        },
        'place-order' => static function (WorldCase $case, int $variant): string {
            veAssertInitialState($case);
            $before = $case->countTable('orders');
            $product = $case->catalog->productBySku(sprintf('sku-%05d', 3 + ($variant % 7)));
            $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
            $customer = $case->db->fetchOne('SELECT id FROM customers WHERE email = ?', [sprintf('customer-%05d@example.test', 1 + ($variant % 5))]);
            $reference = 'probe-order-' . $variant;
            $case->orders->placeOrder($reference, (int) $customer['id'], [[
                'productId' => (int) $product['id'],
                'warehouseId' => (int) $warehouse['id'],
                'quantity' => 1 + ($variant % 2),
            ]]);
            if ($case->countTable('orders') !== $before + 1) {
                throw new RuntimeException('order count did not increase by one');
            }
            return "order {$reference} placed";
        },
        'price-determinism' => static function (WorldCase $case, int $variant): string {
            veAssertInitialState($case);
            $i = 5 + ($variant % 9);
            $product = $case->catalog->productBySku(sprintf('sku-%05d', $i));
            $expected = 500 + (($i * 37) % 9000);
            if ((int) $product['price_minor'] !== $expected) {
                throw new RuntimeException('price mismatch');
            }
            return 'price ok';
        },
        'cancel-order' => static function (WorldCase $case, int $variant): string {
            veAssertInitialState($case);
            $reference = sprintf('hw-order-%06d', 1 + ($variant % 10));
            $order = $case->orders->orderByReference($reference);
            if ($order['status'] === 'cancelled') {
                // pick another seeded order for this probe
                $reference = sprintf('hw-order-%06d', 11 + ($variant % 10));
                $order = $case->orders->orderByReference($reference);
            }
            $case->orders->cancelOrder((int) $order['id']);
            return "order {$reference} cancelled";
        },
        'catalog-distribution' => static function (WorldCase $case, int $variant): string {
            veAssertInitialState($case);
            $count = $case->countTable('products');
            if ($count !== $case->world->profile->products) {
                throw new RuntimeException('product count mismatch');
            }
            return "products = {$count}";
        },
    ];
}

/**
 * The initial-state contract every probe relies on. A leak from a previous
 * probe in the same process throws IsolationViolation — in every arm.
 */
function veAssertInitialState(WorldCase $case): void
{
    $actual = $case->countTable('orders');
    $expected = $case->world->profile->orders;
    if ($actual !== $expected) {
        throw new IsolationViolation("orders count {$actual}, expected {$expected} — state leaked across probes");
    }
}

/** @return list<array{0: string, 1: int}> */
function veProbePlan(int $n): array
{
    $types = array_keys(veProbes());
    $plan = [];
    for ($i = 0; $i < $n; $i++) {
        $plan[] = [$types[$i % count($types)], intdiv($i, count($types))];
    }
    return $plan;
}

function veWorkerContext(string $runId): WorkerContext
{
    $pid = getmypid();
    return new WorkerContext(new RunContext($runId, 'probe-amortization', 1), 1, $pid === false ? 1 : $pid);
}

/** one probe in a fresh process — pays full preparation and teardown */
function veIndependentProbe(string $type, int $variant, bool $injectFailure): int
{
    $context = veWorkerContext('probe-independent');
    $schema = WorldSchema::prepare($context);
    $world = SharedWorld::prepare($schema, $context);
    try {
        $case = WorldCase::open($world);
        try {
            if ($injectFailure) {
                $case->db->execute('INSERT INTO orders (reference, customer_id, status, total_minor, created_at) VALUES (?, ?, ?, ?, NOW())', ['CORRUPT', 1, 'pending', 0]);
                throw new RuntimeException('injected probe failure after corruption');
            }
            veProbes()[$type]($case, $variant);
        } finally {
            $case->close();
        }
    } finally {
        $world->release();
        $schema->drop();
    }
    return 0;
}

/** runtime arm executed in this process; prints one JSON line */
function veRuntimeArm(int $n, ?int $failAt): array
{
    $started = microtime(true);
    $results = [];
    $violations = [];

    /** @var \Kaly\Tests\Resource\ResourceDefinitions $resources */
    $resources = require dirname(__DIR__, 2) . '/tests/resources.php';
    // runtime open cost (construction, planning, worker acquisition) is inside wall time
    $runtime = new Runtime($resources);

    $probes = veProbes();
    $plan = veProbePlan($n);
    $runtime->invoke(static function (SharedWorld $world) use ($probes, $plan, $failAt, &$results, &$violations): void {
        foreach ($plan as $index => [$type, $variant]) {
            $case = WorldCase::open($world);
            try {
                if ($failAt === $index) {
                    $case->db->execute('INSERT INTO orders (reference, customer_id, status, total_minor, created_at) VALUES (?, ?, ?, ?, NOW())', ['CORRUPT', 1, 'pending', 0]);
                    throw new RuntimeException('injected probe failure after corruption');
                }
                $results[] = $probes[$type]($case, $variant);
            } catch (IsolationViolation $violation) {
                $violations[] = $violation->getMessage();
            } catch (Throwable $e) {
                $results[] = 'probe failed: ' . $e->getMessage();
            } finally {
                $case->close();
            }
        }
    });
    // runtime close (worker release, schema drop) happens inside invoke() teardown — included

    return [
        'wallMs' => (microtime(true) - $started) * 1000.0,
        'results' => $results,
        'violations' => $violations,
        'worldBuilds' => 1,
    ];
}

// --- entry ------------------------------------------------------------------

// Library guard: the generated PHPUnit probe file includes this file for its
// probe definitions; only the CLI entry runs when invoked directly.
if (defined('VE_PROBE_LIB')) {
    return;
}

$mode = $argv[1] ?? null;

if ($mode === 'independent-probe') {
    exit(veIndependentProbe($argv[2] ?? '', (int) ($argv[3] ?? 0), ($argv[4] ?? '') === 'fail'));
}

if ($mode === 'runtime-arm') {
    $n = (int) ($argv[2] ?? 1);
    $failAt = isset($argv[3]) ? (int) $argv[3] : null;
    echo json_encode(veRuntimeArm($n, $failAt), JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

fwrite(STDERR, "modes: independent-probe | runtime-arm (orchestrator: measure-amortization.php)\n");
exit(2);
