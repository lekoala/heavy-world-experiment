<?php

declare(strict_types=1);

/**
 * Phase IV optimization-transfer setup: fetch the two pinned kaly-di source
 * trees used by the replay. The harness never upgrades heavy-world's own
 * dependency lock — the measured library versions live as parallel, pinned
 * source trees, and the child processes select one through an explicit
 * autoloader override, the way kaly-di's own bench harness uses KALY_SRC.
 *
 * Pinned revisions:
 *  - 0.7.1 = aa6e088bb3eb7cde6bff104415e7b05375629f57 (matches vendor lock)
 *  - 0.8.0 = 04434e385b51e4d97b5486ae67ccaf833b3276cc (the transfer target)
 */

$root = dirname(__DIR__);
$target = $root . '/experiments/di-transfer/sources';
$pins = [
    '071' => ['0.7.1', 'aa6e088bb3eb7cde6bff104415e7b05375629f57'],
    '080' => ['0.8.0', '04434e385b51e4d97b5486ae67ccaf833b3276cc'],
];

foreach ($pins as $key => [$tag, $commit]) {
    $dir = $target . '/' . $key;
    if (is_dir($dir . '/.git')) {
        $actual = trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' rev-parse HEAD'));
        if ($actual === $commit) {
            $dirtyExisting = trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' status --porcelain 2>/dev/null'));
            if ($dirtyExisting !== '') {
                throw new RuntimeException("$key: source tree has local modifications");
            }
            echo "$key: already pinned and clean at $tag\n";
            continue;
        }
        // Wrong revision: rebuild from scratch rather than trusting it.
        shell_exec('rm -rf ' . escapeshellarg($dir));
    }
    if (!is_dir($dir)) {
        $clone = 'git clone -q --depth 1 --branch ' . escapeshellarg($tag)
            . ' https://github.com/lekoala/kaly-di ' . escapeshellarg($dir) . ' 2>&1';
        exec($clone, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException("clone failed for $tag: " . implode("\n", $out));
        }
    }
    // Verify the clone is exactly the pinned commit and carries no local
    // modification: the measured library must be the tagged revision, not an
    // approximation of it.
    $head = trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' rev-parse HEAD 2>/dev/null'));
    if ($head !== $commit) {
        throw new RuntimeException("$key: pinned commit mismatch — expected $commit, got $head");
    }
    $dirty = trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' status --porcelain 2>/dev/null'));
    if ($dirty !== '') {
        throw new RuntimeException("$key: source tree has local modifications");
    }
    echo "$key: $tag verified at $commit\n";
}
echo "sources ready under experiments/di-transfer/sources\n";
