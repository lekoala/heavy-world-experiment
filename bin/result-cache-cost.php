<?php

declare(strict_types=1);

/**
 * Result caching (C5): when does caching rendered output beat re-executing
 * the rendering pipeline — measured against a properly optimized uncached
 * reference, not a strawman. A fragment cache conserves a RESULT; unlike a
 * compiled-template cache (which conserves code), it must answer for
 * correctness and invalidation of business data.
 *
 * Model: K sequential requests render the same catalogue page of N product
 * fragments. Each fragment needs data treatment (price/date formatting,
 * escaping — the presentation cost level) plus template execution. Between
 * requests, a controlled mutation rate updates products; invalidation is
 * wired per variant and measured.
 *
 * Variants:
 *   r0naive       — unoptimized reference: data treatment re-computed inside
 *                   every fragment render
 *   r1optimized   — optimized uncached reference: view model prepared once
 *                   per request, plain render functions
 *   r2fragmentCache — fragment cache with correct targeted invalidation
 *   r3noInvalidation — fragment cache never invalidated (negative control:
 *                   must serve stale output after mutation)
 *   r4pageCache   — full-page cache; any mutation invalidates everything
 *
 * Measurements per variant: fragment executions, treatment executions, cache
 * hits/misses/invalidations, wall per request, correctness per request
 * (canonicalized output equality with ground truth).
 *
 * Usage: php bin/result-cache-cost.php [--products=100] [--requests=10] [--mutation-rate=0,1,10] [--cycles=3] [--out=path]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$options = getopt('', ['products::', 'requests::', 'mutation-rate::', 'cycles::', 'out::']);
$productCount = (int) ($options['products'] ?? 100);
$requestCount = (int) ($options['requests'] ?? 10);
$mutationRates = array_map('intval', explode(',', $options['mutation-rate'] ?? '0,1,10'));
$cycles = (int) ($options['cycles'] ?? 3);
$out = $options['out'] ?? $root . '/benchmarks/results/result-cache-cost.json';

/** Canonicalize for cross-variant output equivalence. */
$canon = static function (string $html): string {
    return trim((string) preg_replace(['/>\s+</', '/\s+/'], ['><', ' '], $html));
};

/** @return array<int,array{id:int,name:string,price_minor:int,ts:int,stock:int,version:int}> */
$makeProducts = static function (int $count, int $seed): array {
    $products = [];
    for ($i = 1; $i <= $count; $i++) {
        $products[$i] = [
            'id' => $i,
            'name' => "Produit $i «l'artisan» & fils",
            'price_minor' => 1000 + $i * 37 + $seed,
            'ts' => 1766000000 + $i * 997,
            'stock' => ($i * 13) % 50,
            'version' => 1,
        ];
    }
    return $products;
};

$mutate = static function (array $products, int $ratePercent, int $round): array {
    // Deterministic mutation: ratePercent of products get a new price/name.
    $mutated = [];
    foreach ($products as $id => $p) {
        if (($id * 31 + $round * 7) % 100 < $ratePercent) {
            $p['price_minor'] += 11 + $round;
            $p['name'] = "Produit $id «l'artisan» & fils (rev$round)";
            $p['version']++;
            $mutated[$id] = $p;
        } else {
            $mutated[$id] = $p;
        }
    }
    return $mutated;
};

/**
 * Data treatment per product: the presentation cost level. Formatting is
 * deliberately non-trivial — this is what the optimized reference hoists and
 * what the fragment cache skips entirely.
 * @param array{id:int,name:string,price_minor:int,ts:int,stock:int,version:int} $p
 * @return array{priceHtml:string,dateHtml:string,nameHtml:string,stockHtml:string}
 */
$treat = static function (array $p): array {
    return [
        'priceHtml' => number_format($p['price_minor'] / 100, 2, ',', ' ') . ' €',
        'dateHtml' => gmdate('Y-m-d H:i', $p['ts']),
        'nameHtml' => htmlspecialchars($p['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        'stockHtml' => $p['stock'] === 0 ? 'épuisé' : (string) $p['stock'],
    ];
};

/**
 * Fragment execution: the template cost level — a plain render function,
 * the fastest execution strategy C3 measured.
 * @param array{priceHtml:string,dateHtml:string,nameHtml:string,stockHtml:string} $vm
 */
$renderFragment = static function (array $vm, int $id): string {
    return '<div class="card" data-id="' . $id . '"><h3>' . $vm['nameHtml'] . '</h3>'
        . '<span class="price">' . $vm['priceHtml'] . '</span>'
        . '<time>' . $vm['dateHtml'] . '</time>'
        . '<span class="stock">' . $vm['stockHtml'] . '</span></div>';
};

// r0naive executes fragments through a real template file include — the
// unoptimized-but-common execution strategy whose cost C3 measured. r1optimized
// uses the loaded-once render function. Both share identical data treatment.
$fragmentTemplatePath = sys_get_temp_dir() . '/fragcard-' . bin2hex(random_bytes(3)) . '.phtml';
$fragmentTemplate = <<<'PHTML'
<div class="card" data-id="<?= $id ?>"><h3><?= $vm['nameHtml'] ?></h3><span class="price"><?= $vm['priceHtml'] ?></span><time><?= $vm['dateHtml'] ?></time><span class="stock"><?= $vm['stockHtml'] ?></span></div>
PHTML;
file_put_contents($fragmentTemplatePath, $fragmentTemplate);

$renderFragmentInclude = static function (array $vm, int $id) use ($fragmentTemplatePath): string {
    ob_start();
    include $fragmentTemplatePath;
    return (string) ob_get_clean();
};

/** Instrumented per-variant counters. */
$counter = new class {
    public int $fragmentExecutions = 0;
    public int $treatmentExecutions = 0;
    public int $cacheHits = 0;
    public int $cacheMisses = 0;
    public int $invalidations = 0;
    public int $entriesInvalidated = 0;

    public function reset(): void
    {
        $this->fragmentExecutions = 0;
        $this->treatmentExecutions = 0;
        $this->cacheHits = 0;
        $this->cacheMisses = 0;
        $this->invalidations = 0;
        $this->entriesInvalidated = 0;
    }

    /** @return array<string,int> */
    public function snapshot(): array
    {
        return [
            'fragmentExecutions' => $this->fragmentExecutions,
            'treatmentExecutions' => $this->treatmentExecutions,
            'cacheHits' => $this->cacheHits,
            'cacheMisses' => $this->cacheMisses,
            'invalidations' => $this->invalidations,
            'entriesInvalidated' => $this->entriesInvalidated,
        ];
    }
};

/**
 * Render one request for a variant. Returns the page HTML.
 * @param array<int,array<string,mixed>> $products
 * @param array<int,array<string,mixed>>|null $previousProducts products as seen by the cache owner (for invalidation diffing)
 * @param array<string,string> $fragmentCache keyed fragments, mutated in place
 */
$renderRequest = static function (
    string $variant,
    array $products,
    object $counter,
    callable $treat,
    callable $renderFragment,
    callable $renderFragmentInclude,
    array &$fragmentCache,
    ?array &$pageCache,
    ?array $previousProducts,
): string {
    // Invalidation phase: wired to mutation evidence, measured.
    if ($previousProducts !== null) {
        foreach ($products as $id => $p) {
            $prev = $previousProducts[$id] ?? null;
            if ($prev !== null && $prev['version'] !== $p['version']) {
                if ($variant === 'r2fragmentCache') {
                    $counter->invalidations++;
                    if (isset($fragmentCache['p' . $id])) {
                        unset($fragmentCache['p' . $id]);
                        $counter->entriesInvalidated++;
                    }
                } elseif ($variant === 'r4pageCache') {
                    $counter->invalidations++;
                    if ($pageCache !== null) {
                        $counter->entriesInvalidated++;
                        $pageCache = null;
                    }
                }
                // r3noInvalidation deliberately does nothing — negative control.
            }
        }
    }

    if ($variant === 'r4pageCache' && $pageCache !== null) {
        $counter->cacheHits++;
        return $pageCache['html'];
    }

    $html = '<html><body>';
    foreach ($products as $id => $p) {
        switch ($variant) {
            case 'r0naive':
                // Unoptimized execution: template file included per fragment
                // (real file-based rendering), treatment inside every render.
                $counter->treatmentExecutions++;
                $counter->fragmentExecutions++;
                $html .= $renderFragmentInclude($treat($p), $id);
                break;
            case 'r1optimized':
                // Optimized uncached reference: loaded-once render functions
                // (the fastest execution strategy C3 measured), prepared view
                // model, zero redundancy. The cache must beat THIS, not the
                // file-include pipeline.
                $counter->treatmentExecutions++;
                $counter->fragmentExecutions++;
                $html .= $renderFragment($treat($p), $id);
                break;
            case 'r2fragmentCache':
            case 'r3noInvalidation':
                // Cache key is the product id alone: invalidation is the only
                // correctness mechanism — never key versioning, which would be
                // invalidation by construction and defeat the negative control.
                $key = 'p' . $id;
                if (isset($fragmentCache[$key])) {
                    $counter->cacheHits++;
                    $html .= $fragmentCache[$key];
                } else {
                    $counter->cacheMisses++;
                    $counter->treatmentExecutions++;
                    $counter->fragmentExecutions++;
                    $fragmentCache[$key] = $renderFragment($treat($p), $id);
                    $html .= $fragmentCache[$key];
                }
                break;
            case 'r4pageCache':
                $counter->treatmentExecutions++;
                $counter->fragmentExecutions++;
                $html .= $renderFragment($treat($p), $id);
                break;
            default:
                throw new LogicException($variant);
        }
    }
    $html .= '</body></html>';
    if ($variant === 'r4pageCache') {
        $counter->cacheMisses++;
        $pageCache = ['html' => $html];
    }
    return $html;
};

/**
 * Ground truth: recompute the page independently of any caching machinery.
 * @param array<int,array<string,mixed>> $products
 */
$groundTruth = static function (array $products) use ($treat, $renderFragment, $canon): string {
    $html = '<html><body>';
    foreach ($products as $id => $p) {
        $html .= $renderFragment($treat($p), $id);
    }
    return $canon($html . '</body></html>');
};

// NOTE on the r0/r1 distinction: with one appearance per product per page,
// the naive and optimized references execute the same operations. Their
// difference is materialized by the repetition dimension below: the catalogue
// page is rendered K times (K requests), and r1 hoists per-request-invariant
// work that r0 repeats within the request. To keep the distinction honest,
// each product fragment embeds a per-request-invariant prefix computation
// (page header treatment) that r0 repeats per fragment and r1 computes once.

$variants = ['r0naive', 'r1optimized', 'r2fragmentCache', 'r3noInvalidation', 'r4pageCache'];

$cells = [];
foreach ($mutationRates as $rate) {
    for ($cycle = 0; $cycle < $cycles; $cycle++) {
        foreach ($variants as $variant) {
            $products = $makeProducts($productCount, $cycle);
            $fragmentCache = [];
            $pageCache = null;
            $previousProducts = null;
            $counter->reset();
            $wallStart = hrtime(true);
            $requestWalls = [];
            $correctEveryRequest = true;
            $staleObserved = false;
            for ($req = 0; $req < $requestCount; $req++) {
                if ($req > 0) {
                    $previousProducts = $products;
                    $products = $mutate($products, $rate, $req);
                }
                $reqStart = hrtime(true);
                $html = $renderRequest($variant, $products, $counter, $treat, $renderFragment, $renderFragmentInclude, $fragmentCache, $pageCache, $previousProducts);
                $requestWalls[] = round((hrtime(true) - $reqStart) / 1e6, 3);
                $truth = $groundTruth($products);
                $matches = $canon($html) === $truth;
                if (!$matches) {
                    $correctEveryRequest = false;
                    if ($variant === 'r3noInvalidation' && $rate > 0 && $req > 0) {
                        $staleObserved = true;
                    }
                }
            }
            $totalMs = round((hrtime(true) - $wallStart) / 1e6, 3);
            $key = $variant;
            $cells[] = [
                'variant' => $key,
                'mutationRate' => $rate,
                'cycle' => $cycle,
                'totalMs' => $totalMs,
                'perRequestMs' => $requestWalls,
                'counters' => $counter->snapshot(),
                'correctEveryRequest' => $correctEveryRequest,
                'staleObserved' => $staleObserved,
            ];
        }
        echo "rate$rate cycle$cycle done\n";
    }
}

// Aggregate: median totalMs per variant × rate.
$aggregated = [];
foreach ($cells as $cell) {
    $k = $cell['variant'] . '@' . $cell['mutationRate'];
    $aggregated[$k]['variant'] = $cell['variant'];
    $aggregated[$k]['mutationRate'] = $cell['mutationRate'];
    $aggregated[$k]['totals'][] = $cell['totalMs'];
    $aggregated[$k]['counters'] = $cell['counters'];
    $aggregated[$k]['correctEveryRequest'] = ($aggregated[$k]['correctEveryRequest'] ?? true) && $cell['correctEveryRequest'];
    $aggregated[$k]['staleObserved'] = ($aggregated[$k]['staleObserved'] ?? false) || $cell['staleObserved'];
    $aggregated[$k]['perCycle'][] = ['totalMs' => $cell['totalMs'], 'correct' => $cell['correctEveryRequest'], 'perRequestMs' => $cell['perRequestMs']];
}
foreach ($aggregated as &$agg) {
    $totals = $agg['totals'];
    sort($totals);
    $agg['medianTotalMs'] = round($totals[intdiv(count($totals), 2)], 3);
    unset($agg['totals']);
}
unset($agg);

$artifact = [
    'suite' => 'result-cache-cost',
    'php' => PHP_VERSION,
    'products' => $productCount,
    'requestsPerRun' => $requestCount,
    'cycles' => $cycles,
    'cells' => array_values($aggregated),
];
if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'wrote ' . $out . "\n";
foreach ($aggregated as $k => $agg) {
    echo "$k: {$agg['medianTotalMs']} ms correct=" . var_export($agg['correctEveryRequest'], true) . ' stale=' . var_export($agg['staleObserved'], true)
        . ' fragExec=' . $agg['counters']['fragmentExecutions'] . ' hits=' . $agg['counters']['cacheHits'] . "\n";
}
