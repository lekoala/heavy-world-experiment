<?php

declare(strict_types=1);

use HeavyWorld\RuntimeShift\TemplateRenderer;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('catalog rendering uses the customer-facing heading', function (): void {
        $html = (new TemplateRenderer())->renderCatalog([], 'Ada', 'Heavy World');
        expect($html)->toContain('<h1>Catalogue pour Ada</h1>');
    }),
];
