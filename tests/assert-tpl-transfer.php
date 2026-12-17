<?php

declare(strict_types=1);

/**
 * Structural gate for the kaly-tpl optimization-transfer artifact. Verifies
 * contracts, never timings:
 *
 *  - exact sample count per variant, exact matrix cross-product completeness
 *  - output equivalence: every variant of a cell emits byte-identical hashes
 *  - opcache honesty: children report the state they were spawned with
 *  - output sanity: output length grows with sections count
 *  - source pinning recorded in meta
 *
 * Usage: php tests/assert-tpl-transfer.php [artifact.json] [--sizes=5,20,50] [--samples=3] [--workloads=structural,presentation]
 */

// getopt stops at the first non-option argument, so the artifact path would
// swallow the flags — parse them manually.
$artifactPath = 'benchmarks/results/tpl-transfer-cost.json';
$options = ['sizes' => '5,20,50', 'samples' => '3', 'workloads' => 'structural,presentation'];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(\w+)=(.+)$/', (string) $arg, $m)) {
        $options[$m[1]] = $m[2];
    } elseif (str_ends_with($arg, '.json')) {
        $artifactPath = $arg;
    }
}
$expectedSizes = array_map('intval', explode(',', $options['sizes']));
$expectedSamples = (int) $options['samples'];
$expectedWorkloads = explode(',', $options['workloads']);

if (!is_file($artifactPath)) {
    fwrite(STDERR, "artifact missing: $artifactPath\n");
    exit(1);
}
$artifact = json_decode((string) file_get_contents($artifactPath), true);
if (!is_array($artifact) || !isset($artifact['cells'], $artifact['meta'])) {
    fwrite(STDERR, "artifact malformed\n");
    exit(1);
}

$failures = [];
$fail = static function (string $id, string $message) use (&$failures): void {
    $failures[] = "$id: $message";
};

$cells = $artifact['cells'];
if (!is_array($cells)) {
    $cells = [];
}

$variantKeys = ['item070', 'item080', 'list070', 'list080', 'inline080'];

// ---- matrix completeness ---------------------------------------------------
$expectedKeys = [];
foreach ($expectedWorkloads as $workload) {
    foreach ($expectedSizes as $size) {
        foreach ([false, true] as $opcache) {
            $expectedKeys[] = implode('|', [$workload, "sections$size", $opcache ? 'opcache-on' : 'opcache-off']);
        }
    }
}
foreach ($expectedKeys as $key) {
    if (!isset($cells[$key])) {
        $fail('matrix-cell-present-' . $key, 'matrix cell missing');
    }
}
if (count($cells) !== count($expectedKeys)) {
    $fail('matrix-exact', 'artifact holds ' . count($cells) . ' cells, expected exactly ' . count($expectedKeys));
}

// ---- pinning ---------------------------------------------------------------
$pins = $artifact['meta']['kalyTplRevisions'] ?? [];
if (($pins['0.7.0'] ?? null) !== '288ec1d810bdff4620c923be4f6cf061d12579ea') {
    $fail('pin-070', '0.7.0 pin missing or wrong');
}
if (($pins['0.8.0'] ?? null) !== '6e718b73a014448fbd6502c0544e52a36de2db40') {
    $fail('pin-080', '0.8.0 pin missing or wrong');
}

// ---- per-cell contracts ----------------------------------------------------
$cellsVerified = 0;
foreach ($cells as $cellKey => $cell) {
    if (!is_array($cell) || !isset($cell['variants'])) {
        $fail('cell-shape-' . $cellKey, 'cell malformed');
        continue;
    }
    $expectedOpcache = str_ends_with((string) $cellKey, 'opcache-on');
    foreach ($variantKeys as $vk) {
        $variant = $cell['variants'][$vk] ?? null;
        if (!is_array($variant)) {
            $fail('variant-present-' . $cellKey . '-' . $vk, 'variant missing');
            continue;
        }
        $samples = $variant['samples'] ?? [];
        if (count($samples) !== $expectedSamples) {
            $fail(
                'sample-count-' . $cellKey . '-' . $vk,
                'expected exactly ' . $expectedSamples . ' samples, got ' . count($samples),
            );
        }
        // Every sample is validated individually — hashes, render-seed
        // diversity, output sanity, opcache state, timing presence. The
        // aggregated row is only a summary of these verified raw samples.
        if (!is_array($samples)) {
            $samples = [];
        }
        foreach ($samples as $si => $sample) {
            if (!is_array($sample)) {
                $fail('sample-shape-' . $cellKey . '-' . $vk . '-' . $si, 'sample malformed');
                continue;
            }
            $sid = $cellKey . '-' . $vk . '-s' . $si;
            $hashes = $sample['outputHashes'] ?? [];
            if (!is_array($hashes) || count($hashes) !== 6) {
                $fail('sample-hashes-' . $sid, 'expected 6 per-render hashes per sample');
            } else {
                if (count(array_unique($hashes)) !== count($hashes)) {
                    $fail(
                        'seed-diversity-' . $sid,
                        'render seeds do not produce distinct outputs — data variation missing',
                    );
                }
                foreach ($hashes as $h) {
                    if (!is_string($h) || strlen($h) !== 40) {
                        $fail('hash-shape-' . $sid, 'malformed output hash');
                        break;
                    }
                }
            }
            if (($sample['opcacheActive'] ?? null) !== $expectedOpcache) {
                $fail('opcache-honesty-' . $sid, 'sample opcache state does not match the spawned environment');
            }
            if (($sample['outputLength'] ?? 0) < 100) {
                $fail('output-sane-' . $sid, 'output length implausibly small');
            }
            foreach ([
                'firstRenderMs',
                'warmRenderMedianMs',
                'warmRendersTotalMs',
                'pureRenderLifecycleMs',
                'lifecycleMs',
                'dataPrepMs',
            ] as $tf) {
                $timingValue = $sample[$tf] ?? null;
                if (!is_int($timingValue) && !is_float($timingValue) || $timingValue <= 0) {
                    $fail('timings-present-' . $sid . '-' . $tf, 'timing field missing or zero in sample');
                }
            }
            // the combined lifecycle must exceed the pure render lifecycle by
            // exactly the data preparation — the two are never conflated
            $life = $sample['lifecycleMs'] ?? null;
            $pure = $sample['pureRenderLifecycleMs'] ?? null;
            $prep = $sample['dataPrepMs'] ?? null;
            $numeric = static fn($v): bool => is_int($v) || is_float($v);
            if ($numeric($life) && $numeric($pure) && $numeric($prep)) {
                $gap = $life - $pure;
                if (abs($gap - $prep) > 0.01) {
                    $fail(
                        'lifecycle-composition-' . $sid,
                        'lifecycleMs does not decompose into pureRenderLifecycleMs + dataPrepMs',
                    );
                }
            }
            if (($sample['phpVersion'] ?? '') === '') {
                $fail('php-version-' . $sid, 'child php version not recorded');
            }
        }
        if (($variant['opcacheActive'] ?? null) !== $expectedOpcache) {
            $fail(
                'opcache-honesty-' . $cellKey . '-' . $vk,
                'child opcache state does not match the spawned environment',
            );
        }
        if (($variant['outputLength'] ?? 0) < 100) {
            $fail('output-sane-' . $cellKey . '-' . $vk, 'output length implausibly small');
        }
        if (($variant['warmRenderMedianMs'] ?? 0) <= 0 || ($variant['lifecycleMs'] ?? 0) <= 0) {
            $fail('timings-present-' . $cellKey . '-' . $vk, 'timing fields missing or zero');
        }
    }
    if (($cell['outputEquivalentAcrossVariants'] ?? false) !== true) {
        $fail('output-equivalence-' . $cellKey, 'variants do not emit byte-identical output for the same data');
    }
    // per-sample cross-variant equivalence: for every sample index, every
    // variant must emit byte-identical hashes for the same seeds
    $referenceSamples = $cell['variants']['inline080']['samples'] ?? [];
    if (!is_array($referenceSamples)) {
        $referenceSamples = [];
    }
    foreach ($variantKeys as $vk) {
        $samples = $cell['variants'][$vk]['samples'] ?? [];
        if (!is_array($samples)) {
            $samples = [];
        }
        foreach ($referenceSamples as $si => $refSample) {
            $refHashes = is_array($refSample) ? $refSample['outputHashes'] ?? [] : [];
            $sample = $samples[$si] ?? null;
            $hashes = is_array($sample) ? $sample['outputHashes'] ?? [] : [];
            if ($refHashes !== [] && $hashes !== $refHashes) {
                $fail(
                    'hash-match-' . $cellKey . '-' . $vk . '-s' . $si,
                    'sample ' . $si . ' hashes differ from the inline reference',
                );
            }
        }
    }
    $cellsVerified++;
}

// ---- output scales with size -----------------------------------------------
foreach ($expectedWorkloads as $workload) {
    $lengths = [];
    foreach ($expectedSizes as $size) {
        $key = implode('|', [$workload, "sections$size", 'opcache-off']);
        $lengths[$size] = $cells[$key]['variants']['inline080']['outputLength'] ?? 0;
    }
    $sorted = array_values($lengths);
    sort($sorted);
    if ($sorted !== array_values($lengths) || count(array_unique($sorted)) !== count($sorted)) {
        $fail('output-scales-' . $workload, 'output length does not strictly grow with section count');
    }
}

if ($failures !== []) {
    fwrite(STDERR, "tpl-transfer structural gate failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "tpl-transfer structural contracts hold ($cellsVerified cells)\n";
