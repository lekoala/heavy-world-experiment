<?php

declare(strict_types=1);

namespace HeavyWorld\TplTransfer;

/**
 * Generates the template sets of the kaly-tpl optimization-transfer replay.
 * The same logical page — a layout shell, N sections of 10 items each — is
 * emitted in three consumer structures forming the granularity ladder:
 *
 *  - item:   page inc()s each section; sections render items with each() —
 *            one isolated scope per item (10N item renders + N section renders)
 *  - list:   page inc()s each section; sections foreach their items inline —
 *            one isolated scope per section-list (N renders, zero item renders)
 *  - inline: the page foreaches sections and items itself — zero isolated
 *            scopes for the repeating content
 *
 * Templates are text and byte-identical across library revisions: the only
 * difference between T-A/T-B or T-C0/T-C is the engine source tree. Output
 * equivalence across structures is the correctness contract.
 *
 * @internal experiment-local
 */
final class TransferFixtures
{
    public const ITEMS_PER_SECTION = 10;

    /**
     * @return array{dir: string, data: array<string, mixed>}
     */
    public static function generate(string $baseDir, int $sections, string $workload): array
    {
        $presentation = $workload === 'presentation';
        $dir = $baseDir . '/tpltransfer-' . $sections . '-' . $workload;
        self::writeItem($dir . '/item', $sections, $presentation);
        self::writeList($dir . '/list', $sections, $presentation);
        self::writeInline($dir . '/inline', $sections, $presentation);
        return ['dir' => $dir, 'data' => self::buildData($sections)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildData(int $sections, int $seed = 0): array
    {
        $out = ['pageTitle' => "Heavy World <Catalog> & \"Products\" v$seed", 'sections' => []];
        for ($s = 1; $s <= $sections; $s++) {
            $items = [];
            for ($i = 1; $i <= self::ITEMS_PER_SECTION; $i++) {
                $items[] = [
                    'name' => "Item $s-$i <b>&amp;</b> \"quoted\" r$seed",
                    'price' => ($s * 1000) + ($i * 37) + $seed,
                    'note' => "Note's <tag> & symbols $s.$i.$seed",
                    'ts' => 1766000000 + ($s * 1000) + ($i * 61) + $seed,
                ];
            }
            $out['sections'][] = ['title' => "Section <s$s> & co r$seed", 'items' => $items];
        }
        return $out;
    }

    private static function put(string $dir, string $name, string $content): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/' . $name, $content);
    }

    private static function layout(): string
    {
        return '<!DOCTYPE html><html><head><title><?= $v->e($pageTitle) ?></title></head><body><main><?= $v->content() ?></main></body></html>';
    }

    private static function itemMarkup(bool $presentation, string $var): string
    {
        return (
            '<li><span><?= $v->e($'
            . $var
            . '[\'name\']) ?></span><b><?= $v->e($'
            . $var
            . '[\'price\']) ?></b><i><?= $v->e($'
            . $var
            . '[\'note\']) ?></i>'
            . (
                $presentation
                    ? '<em><?= $v->e(number_format($'
                    . $var
                    . '[\'price\'] / 100, 2, \',\', \' \')) ?>|<?= gmdate(\'Y-m-d H:i\', $'
                    . $var
                    . '[\'ts\']) ?></em>'
                    : ''
            )
            . '</li>'
        );
    }

    /**
     * item structure: sections inc'd per section, items rendered through
     * each() — one isolated scope per item.
     */
    private static function writeItem(string $dir, int $sections, bool $presentation): void
    {
        self::put($dir, 'layout.phtml', self::layout());
        $page = '<?php $v->layout(\'layout\', [\'pageTitle\' => $pageTitle]) ?>';
        for ($i = 1; $i <= $sections; $i++) {
            $page .= '<?= $v->inc(\'section_' . $i . '\', [\'section\' => $sections[' . ($i - 1) . ']]) ?>';
        }
        self::put($dir, 'page.phtml', $page);
        for ($i = 1; $i <= $sections; $i++) {
            self::put(
                $dir,
                'section_' . $i . '.phtml',
                '<section><h2><?= $v->e($section[\'title\']) ?></h2><ul><?= $v->each($section[\'items\'], \'item\', as: \'item\') ?></ul></section>',
            );
        }
        self::put($dir, 'item.phtml', self::itemMarkup($presentation, 'item'));
    }

    /**
     * list structure: sections inc'd per section with the item foreach inside
     * the section template — one isolated scope per section-list.
     */
    private static function writeList(string $dir, int $sections, bool $presentation): void
    {
        self::put($dir, 'layout.phtml', self::layout());
        $page = '<?php $v->layout(\'layout\', [\'pageTitle\' => $pageTitle]) ?>';
        for ($i = 1; $i <= $sections; $i++) {
            $page .= '<?= $v->inc(\'section_' . $i . '\', [\'section\' => $sections[' . ($i - 1) . ']]) ?>';
        }
        self::put($dir, 'page.phtml', $page);
        $loop =
            '<?php foreach ($section[\'items\'] as $item): ?>'
            . self::itemMarkup($presentation, 'item')
            . '<?php endforeach ?>';
        for ($i = 1; $i <= $sections; $i++) {
            self::put(
                $dir,
                'section_' . $i . '.phtml',
                '<section><h2><?= $v->e($section[\'title\']) ?></h2><ul>' . $loop . '</ul></section>',
            );
        }
    }

    /**
     * inline structure: the page itself loops sections and items — no isolated
     * scopes for the repeating content at all.
     */
    private static function writeInline(string $dir, int $sections, bool $presentation): void
    {
        self::put($dir, 'layout.phtml', self::layout());
        $page =
            '<?php $v->layout(\'layout\', [\'pageTitle\' => $pageTitle]) ?>'
            . '<?php foreach ($sections as $section): ?>'
            . '<section><h2><?= $v->e($section[\'title\']) ?></h2><ul>'
            . '<?php foreach ($section[\'items\'] as $item): ?>'
            . self::itemMarkup($presentation, 'item')
            . '<?php endforeach ?>'
            . '</ul></section>'
            . '<?php endforeach ?>';
        self::put($dir, 'page.phtml', $page);
    }
}
