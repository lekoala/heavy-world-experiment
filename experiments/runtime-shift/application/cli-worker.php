<?php

declare(strict_types=1);

use HeavyWorld\RuntimeShift\RuntimeConfig;
use HeavyWorld\RuntimeShift\RuntimeHttpKernel;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$kernel = new RuntimeHttpKernel(RuntimeConfig::fromEnvironment());
while (($line = fgets(STDIN)) !== false) {
    $query = json_decode(trim($line), true);
    if (!is_array($query)) {
        $query = [];
    }
    $result = $kernel->handleQuery($query);
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    fflush(STDOUT);
    if (!$kernel->workerReuseAllowed()) {
        exit(0);
    }
}
