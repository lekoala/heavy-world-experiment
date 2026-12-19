<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use HeavyWorld\Fixtures\WorldProfile;
use HeavyWorld\Fixtures\WorldSeeder;
use HeavyWorld\RepresentationTax\CanonicalEvidence;
use HeavyWorld\RepresentationTax\PaymentAttemptService;
use HeavyWorld\TransactionCost\TransactionCostSchema;
use HeavyWorld\TransactionCost\TransactionTaxRecorder;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['profile::', 'repetitions::', 'out::']);
$profileName = (string) ($options['profile'] ?? 'full');
$repetitions = max(1, (int) ($options['repetitions'] ?? 3));
$out = (string) ($options['out'] ?? 'benchmarks/results/representation-tax.json');
$started = microtime(true);

$profile = match ($profileName) {
    'probe' => WorldProfile::representationProbe(),
    'full' => WorldProfile::representation(),
    default => throw new RuntimeException('Unknown representation profile: ' . $profileName),
};

$schemaName = 'rt_' . bin2hex(random_bytes(4));
$recorder = new TransactionTaxRecorder();
$schema = TransactionCostSchema::create($schemaName, $recorder);

$variants = [
    'r1-doctrine-lazy',
    'r2-doctrine-fetch-join',
    'r3-doctrine-grouped',
    'r4-doctrine-projection',
    'r5-sql-join',
    'r6-sql-grouped',
    'r7-postgres-json',
    'r8-sql-minimal',
];
$shapes = ['simple', 'collection', 'multi-collection'];
$views = ['detailed', 'summary'];

/** @return list<float|int> */
function numericValues(array $samples, callable $picker): array
{
    return array_map(static fn (array $sample): float|int => $picker($sample), $samples);
}

function median(array $values): float
{
    sort($values);
    $count = count($values);
    if ($count === 0) {
        return 0.0;
    }
    $middle = intdiv($count, 2);
    if ($count % 2 === 1) {
        return (float) $values[$middle];
    }
    return ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
}

/** @return array<string,mixed> */
function runChild(string $schemaName, string $variant, string $shape, string $view): array
{
    $command = implode(' ', array_map('escapeshellarg', [
        PHP_BINARY,
        '-d',
        'display_errors=stderr',
        dirname(__DIR__) . '/bin/representation-tax-worker.php',
        $schemaName,
        $variant,
        $shape,
        $view,
    ]));
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start representation worker');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) {
        throw new RuntimeException("Representation worker failed for {$variant}/{$shape}/{$view}: " . trim((string) $stderr));
    }
    $decoded = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException('Representation worker returned invalid JSON');
    }
    return $decoded;
}

/** @return array<string,mixed> */
function runRetentionChild(string $schemaName, string $variant, string $mode): array
{
    $command = implode(' ', array_map('escapeshellarg', [
        PHP_BINARY,
        '-d',
        'display_errors=stderr',
        dirname(__DIR__) . '/bin/representation-tax-retention-worker.php',
        $schemaName,
        $variant,
        'multi-collection',
        'detailed',
        '5',
        $mode,
    ]));
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start representation retention worker');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) {
        throw new RuntimeException("Representation retention worker failed for {$variant}/{$mode}: " . trim((string) $stderr));
    }
    $decoded = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException('Representation retention worker returned invalid JSON');
    }
    return $decoded;
}

try {
    $schema->pdo->exec('CREATE TABLE payment_attempts (
        id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
        order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
        amount_minor INTEGER NOT NULL CHECK (amount_minor >= 0),
        status TEXT NOT NULL CHECK (status IN (\'confirmed\', \'failed\')),
        created_at TIMESTAMPTZ NOT NULL
    )');
    $schema->pdo->exec('CREATE INDEX payment_attempts_order_idx ON payment_attempts(order_id)');

    $services = $schema->services('t1');
    (new WorldSeeder($services['catalog'], $services['customers'], $services['inventory'], $services['orders']))->seed($profile);
    $paymentAttempts = new PaymentAttemptService($schema->db);
    $orders = $schema->db->fetchAll('SELECT id, total_minor FROM orders ORDER BY id');
    foreach ($orders as $order) {
        $paymentAttempts->recordAttempt((int) $order['id'], (int) $order['total_minor'], 'failed');
        $paymentAttempts->recordAttempt((int) $order['id'], (int) $order['total_minor'], 'failed');
        $paymentAttempts->recordAttempt((int) $order['id'], (int) $order['total_minor'], 'confirmed');
    }

    $fixture = [
        'orders' => (int) $schema->db->fetchValue('SELECT COUNT(*) FROM orders'),
        'orderLines' => (int) $schema->db->fetchValue('SELECT COUNT(*) FROM order_lines'),
        'paymentAttempts' => (int) $schema->db->fetchValue('SELECT COUNT(*) FROM payment_attempts'),
        'orderTotalMinor' => (int) $schema->db->fetchValue('SELECT COALESCE(SUM(total_minor), 0) FROM orders'),
        'lineQuantityTotal' => (int) $schema->db->fetchValue('SELECT COALESCE(SUM(quantity), 0) FROM order_lines'),
        'confirmedPaymentMinor' => (int) $schema->db->fetchValue('SELECT COALESCE(SUM(amount_minor), 0) FROM payment_attempts WHERE status = \'confirmed\''),
    ];

    $samplesByCell = [];
    for ($repetition = 0; $repetition < $repetitions; $repetition++) {
        $passShapes = $repetition % 2 === 1 ? array_reverse($shapes) : $shapes;
        $passViews = $repetition % 2 === 1 ? array_reverse($views) : $views;
        $passVariants = $repetition % 2 === 1 ? array_reverse($variants) : $variants;
        foreach ($passShapes as $shape) {
            foreach ($passViews as $view) {
                foreach ($passVariants as $variant) {
                    $sample = runChild($schemaName, $variant, $shape, $view);
                    $sample['derived'] = [
                        'readUsedDeltaBytes' => $sample['memory']['afterRead']['usedBytes'] - $sample['memory']['before']['usedBytes'],
                        'peakReadDeltaBytes' => $sample['memory']['afterRead']['peakBytes'] - $sample['memory']['before']['peakBytes'],
                        'retainedAfterReleaseUsedBytes' => $sample['memory']['afterRelease']['usedBytes'] - $sample['memory']['before']['usedBytes'],
                        'retainedAfterResetUsedBytes' => $sample['memory']['afterReset']['usedBytes'] - $sample['memory']['before']['usedBytes'],
                        'rssAfterResetDeltaBytes' => $sample['memory']['afterReset']['rssBytes'] - $sample['memory']['before']['rssBytes'],
                    ];
                    $samplesByCell[$shape . '/' . $view . '/' . $variant][] = $sample;
                    fwrite(STDERR, ".");
                }
            }
        }
    }
    fwrite(STDERR, "\n");

    $cells = [];
    foreach ($shapes as $shape) {
        foreach ($views as $view) {
            foreach ($variants as $variant) {
                $key = $shape . '/' . $view . '/' . $variant;
                $samples = $samplesByCell[$key] ?? null;
                if (!is_array($samples) || count($samples) !== $repetitions) {
                    throw new RuntimeException('Missing representation samples for ' . $key);
                }
                $cells[$key] = [
                    'shape' => $shape,
                    'view' => $view,
                    'variant' => $variant,
                    'canonicalDigests' => array_values(array_unique(array_column($samples, 'canonicalDigest'))),
                    'samples' => $samples,
                    'median' => [
                        'wallMs' => median(numericValues($samples, static fn (array $s): float => (float) $s['wallMs'])),
                        'cpuMs' => median(numericValues($samples, static fn (array $s): float => (float) $s['cpuMs'])),
                        'driverMs' => median(numericValues($samples, static fn (array $s): float => (float) $s['transfer']['driverMs'])),
                        'statementCount' => median(numericValues($samples, static fn (array $s): int => (int) $s['transfer']['statementCount'])),
                        'rowCount' => median(numericValues($samples, static fn (array $s): int => (int) $s['transfer']['rowCount'])),
                        'columnValueCount' => median(numericValues($samples, static fn (array $s): int => (int) $s['transfer']['columnValueCount'])),
                        'bytesProxy' => median(numericValues($samples, static fn (array $s): int => (int) $s['transfer']['bytesProxy'])),
                        'materializedObjectCount' => median(numericValues($samples, static fn (array $s): int => (int) $s['transfer']['materializedObjectCount'])),
                        'jsonDocumentCount' => median(numericValues($samples, static fn (array $s): int => (int) $s['transfer']['jsonDocumentCount'])),
                        'identityMapEntries' => median(numericValues($samples, static fn (array $s): int => (int) $s['identityMapEntries'])),
                        'readUsedDeltaBytes' => median(numericValues($samples, static fn (array $s): int => (int) $s['derived']['readUsedDeltaBytes'])),
                        'peakReadDeltaBytes' => median(numericValues($samples, static fn (array $s): int => (int) $s['derived']['peakReadDeltaBytes'])),
                        'retainedAfterReleaseUsedBytes' => median(numericValues($samples, static fn (array $s): int => (int) $s['derived']['retainedAfterReleaseUsedBytes'])),
                        'retainedAfterResetUsedBytes' => median(numericValues($samples, static fn (array $s): int => (int) $s['derived']['retainedAfterResetUsedBytes'])),
                        'rssAfterResetDeltaBytes' => median(numericValues($samples, static fn (array $s): int => (int) $s['derived']['rssAfterResetDeltaBytes'])),
                    ],
                ];
            }
        }
    }

    $retentionProbe = [];
    foreach (['r1-doctrine-lazy', 'r2-doctrine-fetch-join', 'r3-doctrine-grouped', 'r4-doctrine-projection', 'r6-sql-grouped', 'r8-sql-minimal'] as $variant) {
        foreach (['retained', 'reset'] as $mode) {
            $retentionProbe[$variant . '/' . $mode] = runRetentionChild($schemaName, $variant, $mode);
        }
    }

    $canonicalDigests = [];
    foreach ($cells as $cell) {
        $group = $cell['shape'] . '/' . $cell['view'];
        $canonicalDigests[$group][$cell['variant']] = $cell['canonicalDigests'];
    }
    $canonical = [];
    foreach ($canonicalDigests as $group => $digests) {
        $canonical[$group] = CanonicalEvidence::aggregate($digests);
    }

    $artifact = [
        'schemaVersion' => 1,
        'suite' => 'representation-tax',
        'generatedAt' => gmdate('c'),
        'environment' => [
            'php' => PHP_VERSION,
            'postgresql' => (string) $schema->db->fetchValue('SHOW server_version'),
            'cpuCores' => (int) trim((string) shell_exec('nproc 2>/dev/null') ?: '0'),
            'dependencies' => [
                'doctrine/orm' => ['version' => InstalledVersions::getVersion('doctrine/orm'), 'reference' => InstalledVersions::getReference('doctrine/orm')],
                'lekoala/kaly-db' => ['version' => InstalledVersions::getVersion('lekoala/kaly-db'), 'reference' => InstalledVersions::getReference('lekoala/kaly-db')],
                'lekoala/kaly-tests' => ['version' => InstalledVersions::getVersion('lekoala/kaly-tests'), 'reference' => InstalledVersions::getReference('lekoala/kaly-tests')],
            ],
        ],
        'profile' => [
            'name' => $profile->name,
            'orders' => $profile->orders,
            'linesPerOrder' => $profile->linesPerOrder,
            'paymentAttemptsPerOrder' => 3,
        ],
        'repetitions' => $repetitions,
        'executionOrder' => 'forward cell order, reversed on odd-numbered repetitions',
        'fixture' => $fixture,
        'canonical' => $canonical,
        'retentionProbe' => $retentionProbe,
        'cells' => $cells,
        'durationMs' => round((microtime(true) - $started) * 1000, 3),
    ];

    if (!is_dir(dirname($out))) {
        mkdir(dirname($out), 0777, true);
    }
    file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    echo $out . "\n";
} finally {
    $schema->drop();
}
