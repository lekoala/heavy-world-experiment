<?php

declare(strict_types=1);

use Hibla\Postgres\PostgresClient;
use Kaly\Core\ModuleConfig;
use Kaly\Di\Definitions;
use Kaly\Http\Session\ArraySessionProvider;
use Kaly\Http\Session\SessionProviderInterface;
use Kaly\View\RendererInterface;
use KalyBenchmark\Database\BenchmarkDatabase;
use KalyBenchmark\Database\HiblaBenchmarkDatabase;
use KalyBenchmark\Database\PdoBenchmarkDatabase;
use KalyBenchmark\View\ProbeRenderer;

return static function (ModuleConfig $module, Definitions $di): void {
    $module->mount('/');

    $host = getenv('RS_DB_HOST') ?: '127.0.0.1';
    $port = (int) (getenv('RS_DB_PORT') ?: 55432);
    $database = getenv('RS_DB_NAME') ?: 'heavy_world_test';
    $user = getenv('RS_DB_USER') ?: 'heavy';
    $password = getenv('RS_DB_PASSWORD') ?: 'heavy';
    $driver = getenv('RS_KALY_DB_DRIVER') ?: 'pdo';

    if ($driver === 'hibla') {
        $client = new PostgresClient([
            'host' => $host,
            'port' => $port,
            'username' => $user,
            'password' => $password,
            'database' => $database,
        ], maxConnections: max(1, (int) (getenv('RS_DB_POOL') ?: 32)), enableStatementCache: true);
        $benchmarkDatabase = new HiblaBenchmarkDatabase($client);
    } elseif ($driver === 'pdo') {
        $quote = static fn(string $value): string => "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
        $pdoFactory = static fn(): PDO => PDO::connect('pgsql:host=' . $quote($host) . ';port=' . $port . ';dbname=' . $quote($database), $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_PERSISTENT => true,
        ]);
        $benchmarkDatabase = new PdoBenchmarkDatabase($pdoFactory);
    } else {
        throw new InvalidArgumentException('unknown benchmark database driver ' . $driver);
    }

    $di->instance(BenchmarkDatabase::class, $benchmarkDatabase);
    $di->instance(SessionProviderInterface::class, new ArraySessionProvider());
    $di->instance(RendererInterface::class, new ProbeRenderer());
};
