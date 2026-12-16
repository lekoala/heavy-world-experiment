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
    public static function generate(string $baseDir, int $sections): array
    {
        $dir = $baseDir . '/tpl' . $sections;
        self::writeNative($dir . '/native', $sections);
        self::writeKaly($dir . '/kaly', $sections);
        self::writeTwig($dir . '/twig', $sections);
        return ['dir' => $dir, 'sections' => $sections, 'data' => self::buildData($sections)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildData(int $sections): array
    {
        $out = ['pageTitle' => 'Heavy World <Catalog> & "Products"', 'sections' => []];
        for ($s = 1; $s <= $sections; $s++) {
            $items = [];
            for ($i = 1; $i <= self::ITEMS_PER_SECTION; $i++) {
                $items[] = [
                    'name' => "Item $s-$i <b>&amp;</b> \"quoted\"",
                    'price' => $s * 1000 + $i * 37,
                    'note' => "Note's <tag> & symbols $s.$i",
                ];
            }
            $out['sections'][] = ['title' => "Section <s$s> & co", 'items' => $items];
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

    private static function writeNative(string $dir, int $sections): void
    {
        $esc = static fn(string $expr): string => "htmlspecialchars((string) ($expr), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')";

        self::put($dir, 'layout.php', '<!DOCTYPE html><html><head><title><?= ' . $esc('$pageTitle') . ' ?></title></head><body><main><?= $content ?></main></body></html>');

        $loop = '<?php' . "\n" . '$content = "";' . "\n";
        for ($i = 1; $i <= $sections; $i++) {
            $loop .= '$section = $sections[' . ($i - 1) . '];' . "\n"
                . 'ob_start();' . "\n"
                . 'require __DIR__ . \'/section_' . $i . '.php\';' . "\n"
                . '$content .= ob_get_clean();' . "\n";
        }
        $loop .= 'ob_start();' . "\n" . 'require __DIR__ . \'/layout.php\';' . "\n" . 'echo ob_get_clean();' . "\n";
        self::put($dir, 'page.php', $loop);

        $itemLoop = '<?php foreach ($section[\'items\'] as $item) { ob_start(); require __DIR__ . \'/item.php\'; echo ob_get_clean(); } ?>';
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
            '<li><span><?= ' . $esc('$item[\'name\']') . ' ?></span><b><?= ' . $esc('$item[\'price\']') . ' ?></b><i><?= ' . $esc('$item[\'note\']') . ' ?></i></li>'
        );
    }

    private static function writeKaly(string $dir, int $sections): void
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
            '<li><span><?= $v->e($item[\'name\']) ?></span><b><?= $v->e($item[\'price\']) ?></b><i><?= $v->e($item[\'note\']) ?></i></li>'
        );
    }

    private static function writeTwig(string $dir, int $sections): void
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
            '<li><span>{{ item.name }}</span><b>{{ item.price }}</b><i>{{ item.note }}</i></li>'
        );
    }
}
