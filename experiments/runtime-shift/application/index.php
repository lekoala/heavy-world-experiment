<?php

declare(strict_types=1);

use HeavyWorld\RuntimeShift\RuntimeConfig;
use HeavyWorld\RuntimeShift\RuntimeHttpKernel;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$kernel = new RuntimeHttpKernel(RuntimeConfig::fromEnvironment());
$result = $kernel->handleQuery($_GET);

http_response_code($result['status']);
header('Content-Type: application/json');
echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
