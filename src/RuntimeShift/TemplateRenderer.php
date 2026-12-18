<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

/** Native loaded-once renderer: the optimized execution shape established by Phase IV. */
final class TemplateRenderer
{
    /** @param list<array<string,mixed>> $products */
    public function renderCatalog(array $products, string $user, string $organization): string
    {
        $html = '<!doctype html><html><body data-org="' . htmlspecialchars($organization, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        $html .= '<h1>Catalogue pour ' . htmlspecialchars($user, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h1><main>';
        foreach ($products as $product) {
            $html .= '<article data-sku="' . htmlspecialchars((string) $product['sku'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . '<h2>' . htmlspecialchars((string) $product['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h2>'
                . '<span>' . number_format(((int) $product['price_minor']) / 100, 2, ',', ' ') . ' €</span>'
                . '</article>';
        }
        return $html . '</main></body></html>';
    }
}
