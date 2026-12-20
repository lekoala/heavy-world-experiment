<?php

declare(strict_types=1);

$experiment = dirname(__DIR__) . '/experiments/real-site-concurrency';
$out = $argv[1] ?? null;

$groups = [
    'sharedBusinessCode' => [
        'kaly-app/modules/Benchmark/src/Controller/BenchmarkController.php',
        'kaly-app/modules/Benchmark/src/Repository/ProductRepository.php',
        'kaly-app/modules/Benchmark/src/Database/BenchmarkDatabase.php',
    ],
    'runtimeOrDriverAdapters' => [
        'kaly-app/modules/Benchmark/config.php',
        'kaly-app/modules/Benchmark/src/Database/PdoBenchmarkDatabase.php',
        'kaly-app/modules/Benchmark/src/Database/HiblaBenchmarkDatabase.php',
        'kaly-app/public/index.php',
        'servers/hibla-kaly.php',
    ],
    'isolationProbeSupport' => [
        'kaly-app/modules/Benchmark/src/Controller/IsolationController.php',
        'kaly-app/modules/Benchmark/src/Repository/IsolationRepository.php',
        'kaly-app/modules/Benchmark/src/View/ProbeRenderer.php',
        'bin/kaly-portability-isolation.php',
    ],
];
$runtimeTokens = ['Hibla', 'await', 'Fiber', 'Promise', 'PostgresClient', 'HttpServer', 'PDO'];
$artifactGroups = [];
foreach ($groups as $group => $files) {
    $rows = [];
    foreach ($files as $relative) {
        $path = str_starts_with($relative, 'bin/') ? dirname(__DIR__) . '/' . $relative : $experiment . '/' . $relative;
        $source = (string) file_get_contents($path);
        $tokens = [];
        foreach ($runtimeTokens as $token) {
            $count = substr_count($source, $token);
            if ($count > 0) {
                $tokens[$token] = $count;
            }
        }
        $rows[] = [
            'file' => $relative,
            'lines' => substr_count($source, "\n") + 1,
            'bytes' => strlen($source),
            'runtimeOrDriverTokens' => $tokens,
        ];
    }
    $artifactGroups[$group] = [
        'files' => count($rows),
        'lines' => array_sum(array_column($rows, 'lines')),
        'bytes' => array_sum(array_column($rows, 'bytes')),
        'entries' => $rows,
    ];
}
$businessTokenTotal = 0;
foreach ($artifactGroups['sharedBusinessCode']['entries'] as $row) {
    $businessTokenTotal += array_sum($row['runtimeOrDriverTokens']);
}
$composer = json_decode((string) file_get_contents($experiment . '/kaly-app/composer.json'), true);
$repositories = $composer['repositories'] ?? [];
$localPathRepositories = [];
foreach (is_array($repositories) ? (array_values($repositories) === $repositories ? $repositories : [$repositories]) : [] as $repository) {
    if (is_array($repository) && in_array($repository['type'] ?? null, ['path', 'artifact'], true)) {
        $localPathRepositories[] = $repository;
    }
}
$frameworkConsumption = [
    'package' => 'lekoala/kaly',
    'constraint' => $composer['require']['lekoala/kaly'] ?? null,
    'localPathRepositories' => $localPathRepositories,
    'patchPluginPresent' => isset($composer['extra']['patches']) || isset($composer['extra']['patches-file']),
];

$artifact = [
    'suite' => 'kaly-portability-surface',
    'generatedAt' => gmdate(DATE_ATOM),
    'correct' => $businessTokenTotal === 0 && $localPathRepositories === [] && !$frameworkConsumption['patchPluginPresent'],
    'measurement' => [
        'runtimeTokens' => $runtimeTokens,
        'businessRuntimeTokenTotal' => $businessTokenTotal,
        'frameworkConsumption' => $frameworkConsumption,
    ],
    'groups' => $artifactGroups,
];
$json = json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if (is_string($out)) {
    file_put_contents($out, $json . "\n");
}
echo $json, "\n";
exit($artifact['correct'] ? 0 : 1);
