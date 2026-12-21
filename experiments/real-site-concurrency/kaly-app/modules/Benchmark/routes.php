<?php

declare(strict_types=1);

use Kaly\Core\ModuleConfig;
use Kaly\Router\Routes;
use KalyBenchmark\Controller\BenchmarkController;
use KalyBenchmark\Controller\IsolationController;

return static function (ModuleConfig $module): void {
    $module->routes(static function (Routes $routes): void {
        $routes->get('/static', [BenchmarkController::class, 'static'])->name('static');
        $routes->get('/read', [BenchmarkController::class, 'read'])->name('read');
        $routes->get('/wait', [BenchmarkController::class, 'wait'])->name('wait');
        $routes->get('/catalog', [BenchmarkController::class, 'catalog'])->name('catalog');
        $routes->get('/report', [BenchmarkController::class, 'report'])->name('report');
        $routes->get('/checkout', [BenchmarkController::class, 'checkout'])->name('checkout');
        $routes->get('/isolate/{token}', [IsolationController::class, 'isolate'])->name('isolate');
    });
};
