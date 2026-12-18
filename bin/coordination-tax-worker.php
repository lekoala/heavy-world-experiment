#!/usr/bin/env php
<?php

declare(strict_types=1);

use HeavyWorld\CoordinationTax\CoordinationWorkerRuntime;

require dirname(__DIR__) . '/vendor/autoload.php';

$configFile = (string) ($argv[1] ?? '');
$resultFile = (string) ($argv[2] ?? '');
if (!is_file($configFile) || $resultFile === '') {
    fwrite(STDERR, "usage: coordination-tax-worker CONFIG RESULT\n");
    exit(2);
}

$config = json_decode((string) file_get_contents($configFile), true, 512, JSON_THROW_ON_ERROR);
try {
    $result = CoordinationWorkerRuntime::run($config);
    $result['workerOutcome'] = 'completed';
} catch (Throwable $error) {
    $result = [
        'workerOutcome' => 'error',
        'class' => $error::class,
        'message' => $error->getMessage(),
        'operations' => [],
    ];
}
file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
