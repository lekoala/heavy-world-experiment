<?php

declare(strict_types=1);

/**
 * Child process for C5: executes ONE catalogue-page request with fresh state —
 * the PHP-FPM per-request model. The fragment/page cache backend is the shared
 * filesystem directory, persistent across processes: a hit here is a real
 * cross-process cache hit, not in-process repetition.
 *
 * Page structure (multiple fragment types, realistic shape):
 *   - sidebar fragment: top-stock products (data-dependent, expensive treatment)
 *   - N product card fragments (data-dependent: name, price, date, stock)
 *
 * Usage: php bin/result-cache-request.php <variant> <schema> <cache-dir> <products> <page-size>
 * Output: one JSON line with counters, phase timings and output hash.
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

[$script, $variant, $schema, $cacheDir, $productCount, $pageSize] = [$argv[0], $argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? '', (int) ($argv[4] ?? 0), (int) ($argv[5] ?? 0)];

$dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
$user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
$password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$counter = [
    'sqlQueries' => 0,
    'cacheReads' => 0,
    'cacheWrites' => 0,
    'cacheHits' => 0,
    'cacheMisses' => 0,
    'invalidations' => 0,
    'entriesInvalidated' => 0,
    'fragmentExecutions' => 0,
    'treatmentExecutions' => 0,
];
$phase = ['sqlMs' => 0.0, 'treatmentMs' => 0.0, 'executionMs' => 0.0, 'cacheIoMs' => 0.0];

$query = static function (string $sql) use ($pdo, &$counter, &$phase): array {
    $counter['sqlQueries']++;
    $start = hrtime(true);
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $phase['sqlMs'] += (hrtime(true) - $start) / 1e6;
    return $rows;
};

/**
 * Data treatment: measurable transformation of raw rows into a view model —
 * distinct from raw data and from string concatenation.
 * @param array<string,mixed> $row
 */
$treat = static function (array $row) use (&$counter, &$phase): array {
    $counter['treatmentExecutions']++;
    $start = hrtime(true);
    // Non-trivial presentation work: formatting, conditionals, escaping.
    $priceParts = number_format(((int) $row['price_minor']) / 100, 2, ',', ' ');
    $vm = [
        'nameHtml' => htmlspecialchars((string) $row['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        'priceHtml' => preg_replace('/,00$/', ',-', $priceParts) . ' €',
        'dateHtml' => gmdate('Y-m-d H:i', (int) $row['ts']),
        'stockHtml' => (int) $row['stock'] === 0 ? 'épuisé' : ((int) $row['stock'] < 5 ? 'plus que ' . (int) $row['stock'] : (string) $row['stock']),
        'stockClass' => (int) $row['stock'] === 0 ? 'out' : ((int) $row['stock'] < 5 ? 'low' : 'ok'),
    ];
    $phase['treatmentMs'] += (hrtime(true) - $start) / 1e6;
    return $vm;
};

/**
 * Template execution — loaded-once render function (the optimized strategy).
 */
$renderCard = static function (array $vm, int $id) use (&$counter, &$phase): string {
    $counter['fragmentExecutions']++;
    $start = hrtime(true);
    $html = '<div class="card" data-id="' . $id . '"><h3>' . $vm['nameHtml'] . '</h3>'
        . '<span class="price">' . $vm['priceHtml'] . '</span>'
        . '<time>' . $vm['dateHtml'] . '</time>'
        . '<span class="stock ' . $vm['stockClass'] . '">' . $vm['stockHtml'] . '</span></div>';
    $phase['executionMs'] += (hrtime(true) - $start) / 1e6;
    return $html;
};

// r0's execution context: a real template file include per fragment.
$cardTemplatePath = $cacheDir . '/card.phtml';
if (!is_file($cardTemplatePath)) {
    file_put_contents($cardTemplatePath, <<<'PHTML'
<div class="card" data-id="<?= $id ?>"><h3><?= $vm['nameHtml'] ?></h3><span class="price"><?= $vm['priceHtml'] ?></span><time><?= $vm['dateHtml'] ?></time><span class="stock <?= $vm['stockClass'] ?>"><?= $vm['stockHtml'] ?></span></div>
PHTML);
}
$renderCardInclude = static function (array $vm, int $id) use (&$counter, &$phase, $cardTemplatePath): string {
    $counter['fragmentExecutions']++;
    $start = hrtime(true);
    ob_start();
    include $cardTemplatePath;
    $html = (string) ob_get_clean();
    $phase['executionMs'] += (hrtime(true) - $start) / 1e6;
    return $html;
};

$cacheRead = static function (string $key) use ($cacheDir, &$counter, &$phase): ?string {
    $counter['cacheReads']++;
    $start = hrtime(true);
    $path = $cacheDir . '/' . $key . '.html';
    $content = is_file($path) ? (string) file_get_contents($path) : null;
    $phase['cacheIoMs'] += (hrtime(true) - $start) / 1e6;
    return $content === '' ? null : $content;
};

$cacheWrite = static function (string $key, string $html) use ($cacheDir, &$counter, &$phase): void {
    $counter['cacheWrites']++;
    $start = hrtime(true);
    file_put_contents($cacheDir . '/' . $key . '.html', $html);
    $phase['cacheIoMs'] += (hrtime(true) - $start) / 1e6;
};

$cacheDelete = static function (string $key) use ($cacheDir, &$counter, &$phase): bool {
    $start = hrtime(true);
    $path = $cacheDir . '/' . $key . '.html';
    $existed = is_file($path);
    if ($existed) {
        unlink($path);
    }
    $phase['cacheIoMs'] += (hrtime(true) - $start) / 1e6;
    return $existed;
};

// Invalidation phase: consume the shared mutation-events log written by the
// mutation process. Correct invalidation is wired to mutation evidence.
$eventsPath = $cacheDir . '/mutations.log';
$events = is_file($eventsPath) ? array_filter(explode("\n", (string) file_get_contents($eventsPath))) : [];
if ($events !== []) {
    foreach ($events as $line) {
        [$eventRound, $mutatedIds] = explode(':', $line);
        if ($variant === 'r2fragmentCache') {
            foreach (explode(',', $mutatedIds) as $mid) {
                $counter['invalidations']++;
                if ($cacheDelete('card-' . $mid)) {
                    $counter['entriesInvalidated']++;
                }
                // The sidebar aggregates stock: any mutation can affect it.
                if ($cacheDelete('sidebar')) {
                    $counter['entriesInvalidated']++;
                }
            }
        } elseif ($variant === 'r4pageCache') {
            $counter['invalidations']++;
            if ($cacheDelete('page')) {
                $counter['entriesInvalidated']++;
            }
        }
        // r3noInvalidation deliberately consumes nothing — negative control.
    }
    if ($variant !== 'r3noInvalidation') {
        file_put_contents($eventsPath, '');
    }
}

// ---- Page rendering ----
$html = '';
$cacheablePage = $variant === 'r4pageCache';
if ($cacheablePage) {
    $cached = $cacheRead('page');
    if ($cached !== null) {
        $counter['cacheHits']++;
        $canonicalCached = trim((string) preg_replace(['/>\s+</', '/\s+/'], ['><', ' '], $cached));
        echo json_encode(['counters' => $counter, 'phase' => $phase, 'hash' => hash('sha256', $canonicalCached)]) . "\n";
        exit(0);
    }
    $counter['cacheMisses']++;
}

// Sidebar fragment: top-stock products — second fragment type, data-dependent.
$renderSidebar = static function () use ($query, $schema, $treat, $renderCard, &$counter): string {
    $rows = $query("SELECT * FROM $schema.products ORDER BY stock DESC LIMIT 3");
    $counter['fragmentExecutions']++;
    $out = '<aside>';
    foreach ($rows as $row) {
        $out .= '<div class="side">' . $treat($row)['nameHtml'] . ':' . $treat($row)['stockHtml'] . '</div>';
    }
    return $out . '</aside>';
};

$sidebarHtml = '';
$sidebarCached = false;
if ($variant === 'r2fragmentCache' || $variant === 'r3noInvalidation') {
    $cached = $cacheRead('sidebar');
    if ($cached !== null) {
        $counter['cacheHits']++;
        $sidebarHtml = $cached;
        $sidebarCached = true;
    } else {
        $counter['cacheMisses']++;
    }
}
if (!$sidebarCached) {
    $sidebarHtml = $renderSidebar();
    if ($variant === 'r2fragmentCache' || $variant === 'r3noInvalidation') {
        $cacheWrite('sidebar', $sidebarHtml);
    }
}

// Product cards. Cached variants first read the lightweight manifest (ids) —
// the minimum any fragment-cached page must know — then load full rows ONLY
// for cache misses, in one batch. Uncached variants load everything directly,
// which is their honest cost.
$cacheable = $variant === 'r2fragmentCache' || $variant === 'r3noInvalidation';
$cardsHtml = '';
if ($cacheable) {
    $ids = array_map('intval', array_column($query("SELECT id FROM $schema.products ORDER BY id LIMIT $pageSize"), 'id'));
    $missIds = [];
    $renderedCards = [];
    foreach ($ids as $id) {
        $cached = $cacheRead('card-' . $id);
        if ($cached !== null) {
            $counter['cacheHits']++;
            $renderedCards[$id] = $cached;
        } else {
            $counter['cacheMisses']++;
            $missIds[] = $id;
        }
    }
    if ($missIds !== []) {
        $idList = implode(',', $missIds);
        foreach ($query("SELECT * FROM $schema.products WHERE id IN ($idList) ORDER BY id") as $row) {
            $id = (int) $row['id'];
            $vm = $treat($row);
            $renderedCards[$id] = $renderCard($vm, $id);
            $cacheWrite('card-' . $id, $renderedCards[$id]);
        }
    }
    foreach ($ids as $id) {
        $cardsHtml .= $renderedCards[$id];
    }
} else {
    foreach ($query("SELECT * FROM $schema.products ORDER BY id LIMIT $pageSize") as $row) {
        $id = (int) $row['id'];
        $vm = $treat($row);
        $cardsHtml .= $variant === 'r0naive' ? $renderCardInclude($vm, $id) : $renderCard($vm, $id);
    }
}

$html = '<html><body>' . $sidebarHtml . '<main>' . $cardsHtml . '</main></body></html>';
if ($cacheablePage) {
    $cacheWrite('page', $html);
}

foreach ($phase as $k => $v) {
    $phase[$k] = round($v, 4);
}
$canonical = trim((string) preg_replace(['/>\s+</', '/\s+/'], ['><', ' '], $html));
echo json_encode(['counters' => $counter, 'phase' => $phase, 'hash' => hash('sha256', $canonical)]) . "\n";
