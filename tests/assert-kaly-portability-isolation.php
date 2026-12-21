<?php

declare(strict_types=1);

$file = $argv[1] ?? null;
if (!is_string($file) || !is_file($file)) {
    fwrite(STDERR, "usage: php tests/assert-kaly-portability-isolation.php <artifact.json>\n");
    exit(2);
}
$artifact = json_decode((string) file_get_contents($file), true);
$required = [
    'responsesPresent', 'deliberateSuspensionsExact', 'tokensIsolated', 'httpContextsDistinct',
    'authenticationIsolated', 'templateSharedAuthIsolated', 'localesIsolated', 'routerParamsIsolated',
    'sessionsIsolated', 'transactionHandlesPinned', 'concurrentTransactionsUseDistinctBackends',
];
$missing = [];
foreach ($required as $check) {
    if (($artifact['checks'][$check] ?? false) !== true) {
        $missing[] = $check;
    }
}
if (($artifact['suite'] ?? null) !== 'kaly-portability-isolation' || ($artifact['correct'] ?? false) !== true || $missing !== []) {
    fwrite(STDERR, "kaly portability isolation assertions failed" . ($missing === [] ? '' : ': ' . implode(', ', $missing)) . "\n");
    exit(1);
}
echo "kaly portability isolation assertions passed\n";
