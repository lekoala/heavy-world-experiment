<?php

declare(strict_types=1);

use HeavyWorld\DiCost\InstantiationRegistry;
use Kaly\Di\Container as KalyContainer;
use Kaly\Di\Definitions;
use Nyholm\Psr7\Factory\Psr17Factory;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;

$scriptStartedNs = hrtime(true);
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$autoloadMs = (hrtime(true) - $scriptStartedNs) / 1e6;

$graphDir = (string) getenv('DI_GRAPH_DIR');
$namespace = (string) getenv('DI_NAMESPACE');
$rootClass = (string) getenv('DI_ROOT');
$variant = (string) getenv('DI_VARIANT');
$rebuild = getenv('DI_REBUILD') === '1';
if ($graphDir === '' || $namespace === '' || $rootClass === '' || $variant === '') {
    throw new RuntimeException('DI graph environment is incomplete');
}

spl_autoload_register(static function (string $class) use ($graphDir, $namespace): void {
    if (!str_starts_with($class, $namespace . '\\')) {
        return;
    }
    $file = $graphDir . '/' . str_replace('\\', '/', substr($class, strlen($namespace) + 1)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

$factory = new Psr17Factory();
$worker = new PSR7Worker(Worker::create(), $factory, $factory, $factory);
$workerReadyMs = (hrtime(true) - $scriptStartedNs) / 1e6;

$now = static fn(): float => hrtime(true) / 1e6;
$timed = static function (callable $operation) use ($now): array {
    $started = $now();
    $result = $operation();
    return [$now() - $started, $result];
};
$buildContainer = static function () use ($variant, $graphDir, $namespace, $timed): array {
    $artifactLoadMs = 0.0;
    $definitionsMs = 0.0;
    if ($variant === 'direct') {
        [$buildMs, $container] = $timed(static function () use ($namespace): object {
            $class = $namespace . '\\Compiled';
            return new $class();
        });
    } elseif ($variant === 'kaly') {
        $services = json_decode((string) file_get_contents($graphDir . '/services.json'), true);
        [$definitionsMs, $definitions] = $timed(static function () use ($services): Definitions {
            $definitions = new Definitions();
            foreach ($services as $service) {
                $definitions->bind($service, $service);
            }
            return $definitions;
        });
        [$buildMs, $container] = $timed(static fn(): KalyContainer => new KalyContainer($definitions));
    } elseif ($variant === 'symfony') {
        [$artifactLoadMs, $container] = $timed(static function () use ($graphDir, $namespace): object {
            require_once $graphDir . '/sf-compiled/container.php';
            $class = 'SfDump\\SfContainer' . $namespace;
            return new $class();
        });
        $buildMs = 0.0;
    } else {
        throw new RuntimeException('Unknown DI variant');
    }
    return [$container, round($artifactLoadMs, 4), round($definitionsMs, 4), round($buildMs, 4)];
};
$resolveRoot = static function (object $container) use ($variant, $rootClass): object {
    if ($variant === 'direct') {
        return $container->build();
    }
    return $container->get(ltrim($rootClass, '\\'));
};

$container = null;
$rootObject = null;
$requestCount = 0;
InstantiationRegistry::reset();

while ($request = $worker->waitRequest()) {
    $requestStarted = $now();
    $requestCount++;
    $builtHere = false;
    $artifactLoadMs = 0.0;
    $definitionsMs = 0.0;
    $buildMs = 0.0;
    try {
        if ($container === null || $rebuild) {
            $beforeBuildInstantiations = InstantiationRegistry::count();
            [$container, $artifactLoadMs, $definitionsMs, $buildMs] = $buildContainer();
            $builtHere = true;
        }
        $beforeResolutionInstantiations = InstantiationRegistry::count();
        // Direct PHP has no container lookup semantics. Once the manually
        // constructed root is retained by the application, reusing it is an
        // object-reference read; rebuilding mode constructs the graph again.
        $reuseRetainedDirectRoot = $variant === 'direct' && !$rebuild && $rootObject !== null;
        [$resolutionMs, $candidateRoot] = $timed(
            static fn(): object => $reuseRetainedDirectRoot ? $rootObject : $resolveRoot($container)
        );
        $resolutionInstantiations = InstantiationRegistry::count() - $beforeResolutionInstantiations;
        $rootIsExpectedClass = $candidateRoot::class === ltrim($rootClass, '\\');
        if (!$rebuild) {
            $rootObject ??= $candidateRoot;
        }
        $rootSameAsFirstRequest = $rootObject !== null && $candidateRoot === $rootObject;
        unset($candidateRoot);
        if ($rebuild) {
            // Rebuilt-request teardown must be able to release both the
            // container and the root graph; retaining the first root here
            // would turn GC into a measurement of an already retained object.
            $container = null;
        }
        [$cleanupMs] = $timed(static function (): null {
            gc_collect_cycles();
            return null;
        });
        $response = $factory->createResponse(200)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode([
            'variant' => $variant,
            'rebuildPerRequest' => $rebuild,
            'workerPid' => getmypid(),
            'requestCount' => $requestCount,
            'processBootstrapMs' => round($workerReadyMs, 4),
            'autoloadMs' => round($autoloadMs, 4),
            'containerBuiltHere' => $builtHere,
            'phasesMs' => [
                'artifactLoad' => $artifactLoadMs,
                'definitions' => $definitionsMs,
                'containerBuild' => $buildMs,
                'rootResolution' => round($resolutionMs, 4),
                'requestCleanup' => round($cleanupMs, 4),
                'handlerTotal' => round($now() - $requestStarted, 4),
            ],
            'resolutionInstantiations' => $resolutionInstantiations,
            'cumulativeInstantiations' => InstantiationRegistry::count(),
            'rootIsExpectedClass' => $rootIsExpectedClass,
            'rootSameAsFirstRequest' => $rootSameAsFirstRequest,
            'memoryBytes' => memory_get_usage(true),
            'peakMemoryBytes' => memory_get_peak_usage(true),
        ], JSON_UNESCAPED_SLASHES));
        $worker->respond($response);
    } catch (Throwable $failure) {
        $worker->getWorker()->error($failure->getMessage());
    }
}
