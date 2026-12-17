<?php

declare(strict_types=1);

/**
 * Phase IV iteration 2 setup: fetch the two pinned kaly-tpl source trees used
 * by the optimization-transfer replay. Same isolation mechanism as iteration
 * 1: heavy-world's lock is untouched, the measured revisions live as parallel
 * pinned trees selected through an autoloader override in each child.
 *
 * Pinned revisions:
 *  - 0.7.0 = 288ec1d810bdff4620c923be4f6cf061d12579ea
 *  - 0.8.0 = 6e718b73a014448fbd6502c0544e52a36de2db40
 */

$root = dirname(__DIR__);
$target = $root . '/experiments/tpl-transfer/sources';
$pins = [
    '070' => ['0.7.0', '288ec1d810bdff4620c923be4f6cf061d12579ea'],
    '080' => ['0.8.0', '6e718b73a014448fbd6502c0544e52a36de2db40'],
];

foreach ($pins as $key => [$tag, $commit]) {
    $dir = $target . '/' . $key;
    if (is_dir($dir . '/.git')) {
        $actual = trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' rev-parse HEAD'));
        if ($actual === $commit) {
            $dirtyExisting = trim((string) shell_exec(
                'git -C ' . escapeshellarg($dir) . ' status --porcelain 2>/dev/null',
            ));
            if ($dirtyExisting !== '') {
                throw new RuntimeException("$key: source tree has local modifications");
            }
            echo "$key: already pinned and clean at $tag\n";
            continue;
        }
        shell_exec('rm -rf ' . escapeshellarg($dir));
    }
    if (!is_dir($dir)) {
        $clone =
            'git clone -q --depth 1 --branch '
            . escapeshellarg($tag)
            . ' https://github.com/lekoala/kaly-tpl '
            . escapeshellarg($dir)
            . ' 2>&1';
        exec($clone, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException("clone failed for $tag: " . implode("\n", $out));
        }
    }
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
echo "sources ready under experiments/tpl-transfer/sources\n";
