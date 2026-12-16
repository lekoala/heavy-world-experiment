<?php

declare(strict_types=1);

namespace HeavyWorld\TplCost;

/**
 * Generates the same logical page in three template dialects — raw PHP
 * includes, kaly-tpl `.phtml` and Twig — so that rendering cost differences
 * come from the engine strategy, not the template content.
 *
 * The page model is realistic: a layout shell, a page composing N distinct
 * section templates, each section looping over 10 items rendered through a
 * shared item partial (the hot reuse path). Data values deliberately require
 * escaping. Escaping semantics are aligned across dialects
 * (ENT_QUOTES | ENT_SUBSTITUTE, UTF-8 — Twig's default).
 *
 * @internal
 */
final class TemplateFixtures
{
    public const ITEMS_PER_SECTION = 10;

    /**
     * @return array{dir: string, sections: int, data: array<string, mixed>}
     */
    public static function generate(string $baseDir, int $sections, string $workload = 'structural'): array
    {
        $dir = $baseDir . '/tpl' . $sections . '-' . $workload;
        $presentation = $workload === 'presentation';
        self::writeNative($dir . '/native', $sections, $presentation);
        self::writeNativeDirect($dir . '/nativedirect', $sections, $presentation);
        self::writeFunctions($dir . '/functions', $sections, $presentation);
        self::writeKaly($dir . '/kaly', $sections, $presentation);
        self::writeTwig($dir . '/twig', $sections, $presentation);
        return ['dir' => $dir, 'sections' => $sections, 'data' => self::buildData($sections)];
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
                    'price' => $s * 1000 + $i * 37 + $seed,
                    'note' => "Note's <tag> & symbols $s.$i.$seed",
                    'ts' => 1766000000 + $s * 1000 + $i * 61 + $seed,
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

    private static function writeNative(string $dir, int $sections, bool $presentation = false)
    {
        $esc = static fn(string $expr): string => "htmlspecialchars((string) ($expr), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')";

        self::put($dir, 'layout.php', '<!DOCTYPE html><html><head><title><?= ' . $esc('$pageTitle') . ' ?></title></head><body><main><?= $content ?></main></body></html>');

        $loop = '<?php' . "\n" . '$content = "";' . "\n";
        for ($i = 1; $i <= $sections; $i++) {
            $loop .= '$section = $sections[' . ($i - 1) . '];' . "\n"
                . 'ob_start(); \\HeavyWorld\\TplCost\\IncludeCounter::$buffers++;' . "\n"
                . '\\HeavyWorld\\TplCost\\IncludeCounter::$includes++; require __DIR__ . \'/section_' . $i . '.php\';' . "\n"
                . '$content .= ob_get_clean();' . "\n";
        }
        $loop .= 'ob_start(); \\HeavyWorld\\TplCost\\IncludeCounter::$buffers++;' . "\n" . '\\HeavyWorld\\TplCost\\IncludeCounter::$includes++; require __DIR__ . \'/layout.php\';' . "\n" . 'echo ob_get_clean();' . "\n";
        self::put($dir, 'page.php', $loop);

        $itemLoop = '<?php foreach ($section[\'items\'] as $item) { ob_start(); \\HeavyWorld\\TplCost\\IncludeCounter::$buffers++; \\HeavyWorld\\TplCost\\IncludeCounter::$includes++; require __DIR__ . \'/item.php\'; echo ob_get_clean(); } ?>';
        for ($i = 1; $i <= $sections; $i++) {
            self::put(
                $dir,
                'section_' . $i . '.php',
                '<section><h2><?= ' . $esc('$section[\'title\']') . ' ?></h2><ul>' . $itemLoop . '</ul></section>'
            );
        }
        self::put(
            $dir,
            'item.php',
            '<li><span><?= ' . $esc('$item[\'name\']') . ' ?></span><b><?= ' . $esc('$item[\'price\']') . ' ?></b><i><?= ' . $esc('$item[\'note\']') . ' ?></i>'
                . ($presentation ? '<em><?= ' . $esc('number_format($item[\'price\'] / 100, 2, \',\', \' \')') . ' ?>|<?= gmdate(\'Y-m-d H:i\', $item[\'ts\']) ?></em>' : '')
                . '</li>'
        );
    }

    /**
     * T0b: direct includes, one single output buffer for the whole page.
     * Isolates the cost of the include machinery from the cost of creating
     * an output buffer per partial.
     */
    /**
     * T0b: direct includes, one single output buffer for the whole page.
     * Isolates the cost of the include machinery from the cost of creating
     * an output buffer per partial.
     */
    private static function writeNativeDirect(string $dir, int $sections, bool $presentation = false)
    {
        $esc = static fn(string $expr): string => "htmlspecialchars((string) ($expr), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')";

        // Layout is split into header and footer: direct rendering streams
        // header, sections, footer inside one single buffer.
        self::put($dir, 'layout_head.php', '<!DOCTYPE html><html><head><title><?= ' . $esc('$pageTitle') . ' ?></title></head><body><main>');
        self::put($dir, 'layout_foot.php', '</main></body></html>');

        $loop = '<?php' . "\n" . 'ob_start(); \HeavyWorld\TplCost\IncludeCounter::$buffers++;' . "\n";
        $loop .= '\HeavyWorld\TplCost\IncludeCounter::$includes++; require __DIR__ . \'/layout_head.php\';' . "\n";
        for ($i = 1; $i <= $sections; $i++) {
            $loop .= '$section = $sections[' . ($i - 1) . '];' . "\n"
                . '\HeavyWorld\TplCost\IncludeCounter::$includes++; require __DIR__ . \'/section_' . $i . '.php\';' . "\n";
        }
        $loop .= '\HeavyWorld\TplCost\IncludeCounter::$includes++; require __DIR__ . \'/layout_foot.php\';' . "\n";
        $loop .= 'echo ob_get_clean();' . "\n";
        self::put($dir, 'page.php', $loop);

        $itemLoop = '<?php foreach ($section[\'items\'] as $item) { \HeavyWorld\TplCost\IncludeCounter::$includes++; require __DIR__ . \'/item.php\'; } ?>';
        for ($i = 1; $i <= $sections; $i++) {
            self::put(
                $dir,
                'section_' . $i . '.php',
                '<section><h2><?= ' . $esc('$section[\'title\']') . ' ?></h2><ul>' . $itemLoop . '</ul></section>'
            );
        }
        self::put(
            $dir,
            'item.php',
            '<li><span><?= ' . $esc('$item[\'name\']') . ' ?></span><b><?= ' . $esc('$item[\'price\']') . ' ?></b><i><?= ' . $esc('$item[\'note\']') . ' ?></i>'
                . ($presentation ? '<em><?= ' . $esc('number_format($item[\'price\'] / 100, 2, \',\', \' \')') . ' ?>|<?= gmdate(\'Y-m-d H:i\', $item[\'ts\']) ?></em>' : '')
                . '</li>'
        );
    }

    /**
     * T0c: render functions loaded once per process — the manual equivalent
     * of a compiled template. One require per process, then pure function
     * calls per render. Isolates what compilation actually buys: not a
     * better language, but loaded-once execution.
     */
    private static function writeFunctions(string $dir, int $sections, bool $presentation = false)
    {
        $esc = static fn(string $expr): string => "htmlspecialchars((string) ($expr), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')";

        // Inline-HTML function bodies: no quoting, exact same output shape.
        $src = '<?php' . "\n";
        $src .= 'function renderItemT(array $item): void {' . "\n"
            . '    \HeavyWorld\TplCost\IncludeCounter::$calls++;' . "\n"
            . '    ?>' . "\n"
            . '<li><span><?= ' . $esc('$item[\'name\']') . ' ?></span><b><?= ' . $esc('$item[\'price\']') . ' ?></b><i><?= ' . $esc('$item[\'note\']') . ' ?></i>'
            . ($presentation ? '<em><?= ' . $esc('number_format($item[\'price\'] / 100, 2, \',\', \' \')') . ' ?>|<?= gmdate(\'Y-m-d H:i\', $item[\'ts\']) ?></em>' : '')
            . '</li>' . "\n"
            . '<?php' . "\n"
            . '}' . "\n";
        for ($i = 1; $i <= $sections; $i++) {
            $src .= 'function renderSectionT' . $i . '(array $section): void {' . "\n"
                . '    \HeavyWorld\TplCost\IncludeCounter::$calls++;' . "\n"
                . '    ?>' . "\n"
                . '<section><h2><?= ' . $esc('$section[\'title\']') . ' ?></h2><ul>' . "\n"
                . '<?php' . "\n"
                . '    foreach ($section[\'items\'] as $item) {' . "\n"
                . '        renderItemT($item);' . "\n"
                . '    }' . "\n"
                . '    ?>' . "\n"
                . '</ul></section>' . "\n"
                . '<?php' . "\n"
                . '}' . "\n";
        }
        $src .= 'function renderPageT(array $data): string {' . "\n"
            . '    \HeavyWorld\TplCost\IncludeCounter::$calls++;' . "\n"
            . '    ob_start(); \HeavyWorld\TplCost\IncludeCounter::$buffers++;' . "\n"
            . '    ?>' . "\n"
            . '<!DOCTYPE html><html><head><title><?= ' . $esc('$data[\'pageTitle\']') . ' ?></title></head><body><main>' . "\n"
            . '<?php' . "\n";
        for ($i = 1; $i <= $sections; $i++) {
            $src .= '    renderSectionT' . $i . '($data[\'sections\'][' . ($i - 1) . ']);' . "\n";
        }
        $src .= '    ?>' . "\n"
            . '</main></body></html>' . "\n"
            . '<?php' . "\n"
            . '    return (string) ob_get_clean();' . "\n"
            . '}' . "\n";
        self::put($dir, 'renderers.php', $src);
    }

    private static function writeKaly(string $dir, int $sections, bool $presentation = false)
    {
        self::put($dir, 'layout.phtml', '<!DOCTYPE html><html><head><title><?= $v->e($pageTitle) ?></title></head><body><main><?= $v->content() ?></main></body></html>');

        $inc = '<?php $v->layout(\'layout\', [\'pageTitle\' => $pageTitle]) ?>';
        for ($i = 1; $i <= $sections; $i++) {
            $inc .= '<?= $v->inc(\'section_' . $i . '\', [\'section\' => $sections[' . ($i - 1) . ']]) ?>';
        }
        self::put($dir, 'page.phtml', $inc);

        for ($i = 1; $i <= $sections; $i++) {
            self::put(
                $dir,
                'section_' . $i . '.phtml',
                '<section><h2><?= $v->e($section[\'title\']) ?></h2><ul><?= $v->each($section[\'items\'], \'item\', as: \'item\') ?></ul></section>'
            );
        }
        self::put(
            $dir,
            'item.phtml',
            '<li><span><?= $v->e($item[\'name\']) ?></span><b><?= $v->e($item[\'price\']) ?></b><i><?= $v->e($item[\'note\']) ?></i>'
                . ($presentation ? '<em><?= $v->e(number_format($item[\'price\'] / 100, 2, \',\', \' \')) ?>|<?= gmdate(\'Y-m-d H:i\', $item[\'ts\']) ?></em>' : '')
                . '</li>'
        );
    }

    private static function writeTwig(string $dir, int $sections, bool $presentation = false)
    {
        self::put($dir, 'layout.twig', '<!DOCTYPE html><html><head><title>{{ pageTitle }}</title></head><body><main>{% block content %}{% endblock %}</main></body></html>');

        $inc = '';
        for ($i = 1; $i <= $sections; $i++) {
            $inc .= '{% include \'section_' . $i . '.twig\' with {section: sections[' . ($i - 1) . ']} only %}';
        }
        self::put($dir, 'page.twig', '{% extends "layout.twig" %}{% block content %}' . $inc . '{% endblock %}');

        for ($i = 1; $i <= $sections; $i++) {
            self::put(
                $dir,
                'section_' . $i . '.twig',
                '<section><h2>{{ section.title }}</h2><ul>{% for item in section.items %}{% include "item.twig" %}{% endfor %}</ul></section>'
            );
        }
        self::put(
            $dir,
            'item.twig',
            '<li><span>{{ item.name }}</span><b>{{ item.price }}</b><i>{{ item.note }}</i>'
                . ($presentation ? '<em>{{ (item.price / 100)|number_format(2, \',\', \' \') }}|{{ item.ts|date(\'Y-m-d H:i\', \'UTC\') }}</em>' : '')
                . '</li>'
        );
    }
}
