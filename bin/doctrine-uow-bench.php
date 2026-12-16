<?php

declare(strict_types=1);

use HeavyWorld\DoctrineUow\DoctrineShop;
use HeavyWorld\DoctrineUow\DoctrineWorld;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['profiles::', 'cycles::', 'orders::', 'variants::', 'out::']);
$profiles = array_values(array_filter(explode(',', (string) ($options['profiles'] ?? 'small,standard'))));
$cycles = max(1, (int) ($options['cycles'] ?? 5));
$orderOverride = isset($options['orders']) ? max(1, (int) $options['orders']) : null;
$variants = array_values(array_filter(explode(',', (string) ($options['variants'] ?? 'd1,d2,d3,d4,d5,d6'))));
$out = (string) ($options['out'] ?? 'benchmarks/results/doctrine-uow-benchmark.json');
$started = microtime(true);

$report = [
    'suite' => 'doctrine-uow-benchmark',
    'generatedAt' => gmdate('c'),
    'protocol' => [
        'environment' => 'committed',
        'isolation' => 'each variant/cycle cell seeds a fresh disposable schema through the real kaly services, then layers a metered Doctrine EntityManager on the same tables',
        'emLifecycle' => 'the EntityManager is cleared between operations to model per-request freshness with constant conditions across variants',
        'cycles' => $cycles,
        'variants' => $variants,
    ],
    'environment' => [
        'php' => PHP_VERSION,
        'doctrineOrm' => \Composer\InstalledVersions::getVersion('doctrine/orm'),
        'doctrineDbal' => \Composer\InstalledVersions::getVersion('doctrine/dbal'),
    ],
    'cells' => [],
];

foreach ($profiles as $profileName) {
    $profile = match ($profileName) {
        'small' => WorldProfile::small(),
        'standard' => WorldProfile::standard(),
        'probe' => WorldProfile::probe(),
        default => throw new RuntimeException('Unknown doctrine benchmark profile: ' . $profileName),
    };
    $operations = $orderOverride ?? ($profileName === 'small' ? 20 : 50);
    foreach ($variants as $variant) {
        $cell = [
            'profile' => $profileName,
            'variant' => $variant,
            'operations' => $operations,
            'cycles' => [],
        ];
        $ok = true;
        for ($cycle = 0; $cycle < $cycles && $ok; $cycle++) {
            $schemaName = 'duowb_' . substr($profileName, 0, 2) . '_' . $variant . '_' . bin2hex(random_bytes(3));
            $recorder = new TransactionTaxRecorder();
            $schema = TransactionCostSchema::create($schemaName, $recorder);
            try {
                $services = $schema->services('t1');
                (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed($profile);
                [$world, $meter] = DoctrineWorld::connect($schemaName);
                $shop = new DoctrineShop($world->em, $world->connection);
                $measurements = [];
                for ($operation = 0; $operation < $operations; $operation++) {
                    $world->em->clear();
                    $meter->reset();
                    $reference = 'DWB-' . $variant . '-' . $cycle . '-' . $operation;
                    $lines = [
                        ['productId' => 1 + ($operation % max(1, $profile->products)), 'warehouseId' => 1, 'quantity' => 1],
                        ['productId' => 1 + (($operation + 1) % max(1, $profile->products)), 'warehouseId' => min(2, $profile->warehouses), 'quantity' => 1],
                    ];
                    $cpuStart = [
                        'user' => (float) (getrusage()['ru_utime.tv_sec'] ?? 0) * 1e6 + (float) (getrusage()['ru_utime.tv_usec'] ?? 0),
                        'sys' => (float) (getrusage()['ru_stime.tv_sec'] ?? 0) * 1e6 + (float) (getrusage()['ru_stime.tv_usec'] ?? 0),
                    ];
                    $start = microtime(true);
                    $shop->placeOrder($variant, $reference, 1, $lines);
                    $wallMs = (microtime(true) - $start) * 1000;
                    $usage = getrusage();
                    $cpuUserMs = (((float) $usage['ru_utime.tv_sec'] * 1e6 + (float) $usage['ru_utime.tv_usec']) - $cpuStart['user']) / 1000;
                    $cpuSysMs = (((float) $usage['ru_stime.tv_sec'] * 1e6 + (float) $usage['ru_stime.tv_usec']) - $cpuStart['sys']) / 1000;
                    $measurements[] = $meter->export() + [
                        'wallMs' => round($wallMs, 4),
                        'cpuUserMs' => round($cpuUserMs, 4),
                        'cpuSysMs' => round($cpuSysMs, 4),
                    ];
                }
                $cell['cycles'][] = ['cycle' => $cycle, 'measurements' => $measurements];
            } finally {
                $schema->drop();
            }
        }
        $report['cells'][] = summarizeCell($cell);
    }
}

/** @param array<string,mixed> $cell */
function summarizeCell(array $cell): array
{
    $wall = [];
    $cpu = [];
    $controlCounts = [];
    $controlMs = [];
    $statements = [];
    $txMs = [];
    $categories = [];
    foreach ($cell['cycles'] as $cycleData) {
        foreach ($cycleData['measurements'] as $measurement) {
            $wall[] = $measurement['wallMs'];
            $cpu[] = $measurement['cpuUserMs'] + $measurement['cpuSysMs'];
            $controlCounts[] = $measurement['controlCount'];
            $controlMs[] = $measurement['controlMs'];
            $statements[] = $measurement['statementCount'];
            $txMs[] = $measurement['explicitTransactionMs'];
            foreach ($measurement['categories'] as $category => $count) {
                $categories[$category] = ($categories[$category] ?? 0) + $count;
            }
        }
    }
    $sampleCount = count($wall);
    sort($wall);
    sort($cpu);
    return $cell + [
        'samples' => $sampleCount,
        'medianWallMs' => round(median($wall), 4),
        'p95WallMs' => round(percentile($wall, 0.95), 4),
        'medianCpuMs' => round(median($cpu), 4),
        'totalControlStatements' => array_sum($controlCounts),
        'medianControlCount' => median($controlCounts),
        'totalControlMs' => round(array_sum($controlMs), 3),
        'medianControlMs' => round(median($controlMs), 4),
        'medianStatementCount' => median($statements),
        'totalStatements' => array_sum($statements),
        'medianExplicitTransactionMs' => round(median($txMs), 4),
        'totalExplicitTransactionMs' => round(array_sum($txMs), 3),
        'medianWallPerControlStatement' => array_sum($controlCounts) > 0 ? round(array_sum($wall) / array_sum($controlCounts), 4) : null,
        'categories' => $categories,
    ];
}

/** @param list<float|int> $values */
function median(array $values): float
{
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $count = count($values);
    $middle = intdiv($count, 2);
    return $count % 2 === 1 ? (float) $values[$middle] : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
}

/** @param list<float|int> $values */
function percentile(array $values, float $quantile): float
{
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $index = min(count($values) - 1, max(0, (int) ceil($quantile * count($values)) - 1));
    return (float) $values[$index];
}

$report['wallMs'] = round((microtime(true) - $started) * 1000, 1);
@mkdir(dirname($out), 0777, true);
file_put_contents($out, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDOUT, 'doctrine-uow benchmark written to ' . $out . PHP_EOL);
