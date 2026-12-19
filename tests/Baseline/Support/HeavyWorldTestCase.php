<?php

declare(strict_types=1);

namespace HeavyWorld\Baseline\Support;

use HeavyWorld\Infra\SharedWorld;
use HeavyWorld\Infra\WorldCase;
use HeavyWorld\Infra\WorldSchema;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\WorkerContext;
use PHPUnit\Framework\TestCase;

/**
 * Reasonably optimized PHPUnit integration baseline.
 *
 * The shared reference world is built once per process and reused across the
 * whole suite; each test case runs inside the fixture isolation boundary
 * provided by WorldCase::open()/close() (strategy-driven transaction or
 * savepoint rollback). This mirrors the validated fixture lifecycle of the
 * laboratory instead of rebuilding the world per test, so that fixture
 * incompetence cannot confound the validation-strategy measurements.
 *
 * The schema is dropped when the process ends.
 */
abstract class HeavyWorldTestCase extends TestCase
{
    private static ?WorldSchema $schema = null;
    private static ?SharedWorld $world = null;

    protected WorldCase $case;

    public static function world(): SharedWorld
    {
        $world = self::$world;
        if ($world !== null) {
            return $world;
        }
        $pid = getmypid();
        if ($pid === false) {
            $pid = 1;
        }
        $runId = getenv('HEAVY_WORLD_PHPUNIT_RUN') ?: 'phpunit' . $pid;
        $context = new WorkerContext(new RunContext($runId, 'phpunit-baseline', 1), 1, $pid);
        self::$schema = WorldSchema::prepare($context);
        $world = SharedWorld::prepare(self::$schema, $context);
        self::$world = $world;
        register_shutdown_function(static function (): void {
            self::$world?->release();
            self::$schema?->drop();
            self::$world = null;
            self::$schema = null;
        });
        return $world;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->case = WorldCase::open(self::world());
    }

    protected function tearDown(): void
    {
        $this->case->close();
        parent::tearDown();
    }
}
