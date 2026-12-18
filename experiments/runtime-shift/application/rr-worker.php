<?php

declare(strict_types=1);

use HeavyWorld\RuntimeShift\RuntimeConfig;
use HeavyWorld\RuntimeShift\RuntimeHttpKernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$kernel = new RuntimeHttpKernel(RuntimeConfig::fromEnvironment());
$factory = new Psr17Factory();
$psr7 = new PSR7Worker(Worker::create(), $factory, $factory, $factory);

while (true) {
    try {
        $request = $psr7->waitRequest();
        if ($request === null) {
            break;
        }
    } catch (Throwable) {
        $psr7->respond(new Response(400, ['Content-Type' => 'application/json'], '{"error":"invalid request"}'));
        continue;
    }

    try {
        $result = $kernel->handleQuery($request->getQueryParams());
        $psr7->respond(new Response(
            $result['status'],
            ['Content-Type' => 'application/json'],
            json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ));
    } catch (Throwable $failure) {
        $psr7->respond(new Response(
            500,
            ['Content-Type' => 'application/json'],
            json_encode(['error' => $failure->getMessage(), 'exceptionClass' => $failure::class], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ));
    }
    gc_collect_cycles();
    if (!$kernel->workerReuseAllowed()) {
        break;
    }
}
