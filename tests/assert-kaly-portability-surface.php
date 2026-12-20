<?php

declare(strict_types=1);

$file = $argv[1] ?? null;
if (!is_string($file) || !is_file($file)) {
    fwrite(STDERR, "usage: php tests/assert-kaly-portability-surface.php <artifact.json>\n");
    exit(2);
}
$artifact = json_decode((string) file_get_contents($file), true);
$failures = [];
if (($artifact['suite'] ?? null) !== 'kaly-portability-surface') {
    $failures[] = 'suite identity mismatch';
}
if (($artifact['correct'] ?? false) !== true) {
    $failures[] = 'artifact is not correct';
}
if (($artifact['measurement']['businessRuntimeTokenTotal'] ?? 1) !== 0) {
    $failures[] = 'shared business code contains runtime or driver tokens';
}
if (($artifact['measurement']['frameworkConsumption']['constraint'] ?? null) === null) {
    $failures[] = 'Kaly is not consumed as a Composer package';
}
if (($artifact['measurement']['frameworkConsumption']['localPathRepositories'] ?? [1]) !== []) {
    $failures[] = 'Kaly is consumed through a local path repository';
}
if (($artifact['measurement']['frameworkConsumption']['patchPluginPresent'] ?? true) !== false) {
    $failures[] = 'a Composer patch plugin is present';
}
foreach (['sharedBusinessCode', 'runtimeOrDriverAdapters', 'isolationProbeSupport'] as $group) {
    if (($artifact['groups'][$group]['files'] ?? 0) < 1 || ($artifact['groups'][$group]['lines'] ?? 0) < 1) {
        $failures[] = 'missing measured group ' . $group;
    }
}
if ($failures !== []) {
    fwrite(STDERR, "kaly portability surface assertions failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "kaly portability surface assertions passed\n";
