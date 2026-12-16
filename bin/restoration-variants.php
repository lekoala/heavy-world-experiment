#!/usr/bin/env php
<?php

declare(strict_types=1);

use HeavyWorld\CrossProcess\CrossProcessManager;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['profiles::', 'cycles::', 'standard-cycles::', 'out::']);
$profiles = array_values(array_filter(explode(',', (string) ($options['profiles'] ?? 'small,standard'))));
$cycleOverride = isset($options['cycles']) ? (int) $options['cycles'] : null;
$smallCycles = $cycleOverride ?? 20;
$standardCycles = $cycleOverride ?? (isset($options['standard-cycles']) ? (int) $options['standard-cycles'] : 10);
$out = (string) ($options['out'] ?? 'benchmarks/results/cross-process-restoration-variants.json');
$variants = ['r0', 'r1', 'r2', 'r3', 'r4'];
$cells = [];
$deadlockProbe = databaseWideStats();
$startedAt = microtime(true);

foreach ($profiles as $profile) {
    $cycles = $profile === 'small' ? $smallCycles : $standardCycles;
    $worlds = [];
    $profileStart = microtime(true);

    try {
        foreach ($variants as $variant) {
            $run = 'rv' . substr($profile, 0, 2) . $variant . bin2hex(random_bytes(3));
            $runtimeFile = dirname(__DIR__) . '/runtime/' . $run . '.json';
            foreach (['.json', '.events.ndjson'] as $suffix) {
                @unlink(dirname(__DIR__) . '/runtime/' . $run . $suffix);
            }
            $setupStart = microtime(true);
            $manager = CrossProcessManager::initialize($runtimeFile, $run, 'e2', $profile, $variant);
            $setupMs = elapsed($setupStart);

            $manager->mutateIndependent();
            $manager->ensureClean();
            $eventOffset = eventCount($runtimeFile);
            $runtimeData = json_decode((string) file_get_contents($runtimeFile), true, 512, JSON_THROW_ON_ERROR);
            $schema = (string) $runtimeData['schema'];
            $statsBefore = schemaTableStats($schema);

            $worlds[$variant] = [
                'manager' => $manager,
                'run' => $run,
                'runtimeFile' => $runtimeFile,
                'schema' => $schema,
                'setupMs' => $setupMs,
                'eventOffset' => $eventOffset,
                'statsBefore' => $statsBefore,
                'measurements' => [],
            ];
        }

        for ($cycle = 1; $cycle <= $cycles; $cycle++) {
            $order = $cycle % 2 === 1 ? $variants : array_reverse($variants);
            foreach ($order as $variant) {
                $world = $worlds[$variant];
                $manager = $world['manager'];
                $mutationStart = microtime(true);
                $manager->mutateIndependent();
                $mutationMs = elapsed($mutationStart);
                $preparationStart = microtime(true);
                $clean = $manager->ensureClean();
                $preparationMs = elapsed($preparationStart);
                $worlds[$variant]['measurements'][] = [
                    'cycle' => $cycle,
                    'mutationMs' => $mutationMs,
                    'preparationMs' => $preparationMs,
                    'reportedRestorationMs' => is_numeric($clean['durationMs'] ?? null) ? (float) $clean['durationMs'] : null,
                ];
            }
        }

        foreach ($variants as $variant) {
            $world = $worlds[$variant];
            $events = eventsAfter($world['runtimeFile'], $world['eventOffset']);
            $restorations = array_values(array_filter($events, static fn (array $event): bool => ($event['type'] ?? '') === 'restoration'));
            $mutations = array_values(array_filter($events, static fn (array $event): bool => ($event['type'] ?? '') === 'independent_mutation'));
            $measurements = $world['measurements'];
            foreach ($measurements as $index => $measurement) {
                $restoration = $restorations[$index] ?? [];
                $mutation = $mutations[$index] ?? [];
                $measurements[$index]['restorationSqlCount'] = numericInt($restoration['sqlCount'] ?? null);
                $measurements[$index]['restorationTransactionSqlCount'] = numericInt($restoration['transactionSqlCount'] ?? null);
                $measurements[$index]['mutationSqlCount'] = numericInt($mutation['sqlCount'] ?? null);
                $measurements[$index]['mutationTransactionSqlCount'] = numericInt($mutation['transactionSqlCount'] ?? null);
            }
            $statsAfter = schemaTableStats($world['schema']);
            $cleanupStart = microtime(true);
            $world['manager']->dropArtifacts();
            $cleanupMs = elapsed($cleanupStart);
            $cells[] = [
                'profile' => $profile,
                'variant' => $variant,
                'cycles' => $cycles,
                'setupMs' => round($world['setupMs'], 3),
                'cleanupMs' => $cleanupMs,
                'measuredCycleWallMs' => round(array_sum(array_map(static fn (array $row): float => $row['mutationMs'] + $row['preparationMs'], $measurements)), 3),
                'summaries' => [
                    'mutationMsMedian' => round(median(array_map(static fn (array $row): float => $row['mutationMs'], $measurements)), 3),
                    'preparationMsMedian' => round(median(array_map(static fn (array $row): float => $row['preparationMs'], $measurements)), 3),
                    'reportedRestorationMsMedian' => round(median(array_map(static fn (array $row): float => (float) $row['reportedRestorationMs'], $measurements)), 3),
                    'preparationMsMin' => round(min(array_map(static fn (array $row): float => $row['preparationMs'], $measurements)), 3),
                    'preparationMsMax' => round(max(array_map(static fn (array $row): float => $row['preparationMs'], $measurements)), 3),
                    'restorationSqlCountMedian' => medianInt(array_filter(array_map(static fn (array $row): ?int => $row['restorationSqlCount'], $measurements))),
                    'restorationTransactionSqlCountMedian' => medianInt(array_filter(array_map(static fn (array $row): ?int => $row['restorationTransactionSqlCount'], $measurements))),
                    'mutationSqlCountMedian' => medianInt(array_filter(array_map(static fn (array $row): ?int => $row['mutationSqlCount'], $measurements))),
                    'mutationTransactionSqlCountMedian' => medianInt(array_filter(array_map(static fn (array $row): ?int => $row['mutationTransactionSqlCount'], $measurements))),
                ],
                'databaseTableStatsDelta' => diffStats($statsAfter, $world['statsBefore']),
                'measurements' => $measurements,
            ];
        }
    } finally {
        foreach ($worlds as $world) {
            try {
                $world['manager']->dropArtifacts();
            } catch (Throwable) {
            }
            foreach (['.json', '.events.ndjson'] as $suffix) {
                @unlink(dirname(__DIR__) . '/runtime/' . $world['run'] . $suffix);
            }
        }
    }
}

$artifact = [
    'schemaVersion' => 1,
    'experiment' => 'cross-process-restoration-consolidation',
    'protocol' => [
        'variants' => [
            'r0' => 'current E2 reference: dirty triggers, ordered DELETE, exhaustive runtime verification',
            'r1' => 'no dirty-tracking triggers; ordered DELETE; exhaustive runtime verification',
            'r2' => 'dirty triggers; ordered DELETE; no per-restoration exhaustive verification',
            'r3' => 'dirty triggers; bounded multi-table TRUNCATE; exhaustive runtime verification',
            'r4' => 'dirty triggers; bounded multi-table TRUNCATE; no per-restoration exhaustive verification',
        ],
        'profiles' => $profiles,
        'smallCycles' => $smallCycles,
        'standardCycles' => $standardCycles,
        'scenario' => 'one committed business-order mutation followed by unconditional reference restoration; variants alternate forward/reverse order by cycle',
        'setupScope' => 'setup and cleanup are recorded separately from measured mutation+preparation cycles',
        'databaseStatsScope' => 'pg_stat_user_tables deltas are PostgreSQL statistics snapshots and approximate database-side work; sequence and advisory-lock work are outside these counters',
        'sequenceContract' => 'rollback-increments-are-outside-isolation; successful restorations transactionally restore next sequence values with ALTER SEQUENCE, not exact catalog state',
    ],
    'environment' => [
        'php' => PHP_VERSION,
        'postgresql' => postgresqlVersion(),
        'dependencies' => composerDependencyRevisions(),
    ],
    'databaseWideStatsDelta' => diffStats(databaseWideStats(), $deadlockProbe),
    'wallMs' => round(elapsed($startedAt), 3),
    'cells' => $cells,
];

if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'wrote ' . $out . "\n";

function elapsed(float $start): float
{
    return (microtime(true) - $start) * 1000;
}

/** @param list<float> $values */
function median(array $values): float
{
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $middle = intdiv(count($values), 2);
    return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

/** @param list<int> $values */
function medianInt(array $values): int
{
    return (int) round(median(array_map(static fn (int $value): float => (float) $value, array_values($values))));
}

function numericInt(mixed $value): ?int
{
    return is_numeric($value) ? (int) $value : null;
}

function eventCount(string $runtimeFile): int
{
    return count(eventsAfter($runtimeFile, 0));
}

/** @return list<array<string,mixed>> */
function eventsAfter(string $runtimeFile, int $offset): array
{
    $file = substr($runtimeFile, 0, -5) . '.events.ndjson';
    if (!is_file($file)) {
        return [];
    }
    $events = [];
    foreach ((array) file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $event = json_decode((string) $line, true);
        if (is_array($event)) {
            $events[] = $event;
        }
    }
    return array_slice($events, $offset);
}

function adminPdo(): PDO
{
    return new PDO(
        getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
        getenv('HEAVY_WORLD_USER') ?: 'heavy',
        getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

/** @return array<string,int> */
function schemaTableStats(string $schema): array
{
    $statement = adminPdo()->prepare(
        'SELECT COALESCE(SUM(seq_scan), 0) AS seq_scan,
            COALESCE(SUM(idx_scan), 0) AS idx_scan,
            COALESCE(SUM(seq_tup_read), 0) AS rows_returned,
            COALESCE(SUM(idx_tup_fetch), 0) AS rows_fetched,
            COALESCE(SUM(n_tup_ins), 0) AS rows_inserted,
            COALESCE(SUM(n_tup_upd), 0) AS rows_updated,
            COALESCE(SUM(n_tup_del), 0) AS rows_deleted
        FROM pg_stat_user_tables WHERE schemaname = ?',
    );
    $statement->execute([$schema]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? array_map(static fn (mixed $value): int => (int) $value, $row) : [];
}

/** @return array<string,int> */
function databaseWideStats(): array
{
    $row = adminPdo()->query('SELECT xact_commit, xact_rollback, deadlocks FROM pg_stat_database WHERE datname = current_database()')->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? array_map(static fn (mixed $value): int => (int) $value, $row) : [];
}

/** @param array<string,int> $after @param array<string,int> $before @return array<string,int> */
function diffStats(array $after, array $before): array
{
    $diff = [];
    foreach ($after as $key => $value) {
        $diff[$key] = $value - (int) ($before[$key] ?? 0);
    }
    return $diff;
}

function postgresqlVersion(): string
{
    return (string) adminPdo()->query('SHOW server_version')->fetchColumn();
}

/** @return array<string,array{version:string,reference:string}> */
function composerDependencyRevisions(): array
{
    $lockFile = dirname(__DIR__) . '/composer.lock';
    if (!is_file($lockFile)) {
        return [];
    }
    $lock = json_decode((string) file_get_contents($lockFile), true, 512, JSON_THROW_ON_ERROR);
    $result = [];
    foreach (['lekoala/kaly-db', 'lekoala/kaly-tests', 'lekoala/kaly-mago', 'carthage-software/mago'] as $name) {
        foreach (['packages', 'packages-dev'] as $section) {
            foreach (($lock[$section] ?? []) as $package) {
                if (($package['name'] ?? null) === $name) {
                    $result[$name] = [
                        'version' => (string) ($package['version'] ?? 'unknown'),
                        'reference' => (string) ($package['source']['reference'] ?? 'unknown'),
                    ];
                    continue 3;
                }
            }
        }
    }
    return $result;
}
