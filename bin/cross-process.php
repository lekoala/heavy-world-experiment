#!/usr/bin/env php
<?php

declare(strict_types=1);

use HeavyWorld\CrossProcess\CrossProcessManager;
use HeavyWorld\CrossProcess\Runtime;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['runtime::', 'run::', 'strategy::', 'profile::', 'action::', 'delay::', 'variant::']);
$action = (string) ($options['action'] ?? ($argv[1] ?? ''));
$runtimeFile = (string) ($options['runtime'] ?? '');
if ($runtimeFile === '') {
    fwrite(STDERR, "Usage: php bin/cross-process.php --runtime=runtime/x.json --action=init|ensure-clean|state|drop [--run=id --strategy=e4 --profile=small]\n");
    exit(2);
}

try {
    if ($action === 'init') {
        $manager = CrossProcessManager::initialize(
            $runtimeFile,
            (string) ($options['run'] ?? bin2hex(random_bytes(6))),
            (string) ($options['strategy'] ?? 'e4'),
            (string) ($options['profile'] ?? 'small'),
            (string) ($options['variant'] ?? 'r0'),
        );
        $result = ['initialized' => true];
    } else {
        $manager = new CrossProcessManager(Runtime::load($runtimeFile));
        $result = match ($action) {
            'ensure-clean' => $manager->ensureClean(),
            'state' => $manager->state(),
            'perimeter' => $manager->perimeter(),
            'independent-mutation' => $manager->mutateIndependent(),
            'held-independent-mutation' => $manager->mutateIndependentHeld(
                (int) ($options['delay'] ?? 500),
                static function (): void {
                    echo "ready\n";
                    flush();
                },
            ),
            'rollback-probe' => $manager->rollbackProbe(),
            'fail-restoration' => $manager->failRestorationForProbe(),
            'fail-sequence-restoration' => $manager->failAfterSequenceRestorationForProbe(),
            'drop' => drop($manager),
            default => throw new RuntimeException('Unknown action: ' . $action),
        };
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}

/** @return array<string,mixed> */
function drop(CrossProcessManager $manager): array
{
    $manager->dropArtifacts();
    return ['dropped' => true];
}
