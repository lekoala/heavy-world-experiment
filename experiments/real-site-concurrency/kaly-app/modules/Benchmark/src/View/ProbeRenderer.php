<?php

declare(strict_types=1);

namespace KalyBenchmark\View;

use Kaly\View\RendererInterface;

final class ProbeRenderer implements RendererInterface
{
    public function render(string $template, array $data = [], array $shared = []): string
    {
        if ($template !== 'isolate') {
            throw new \RuntimeException('unknown probe template ' . $template);
        }
        $auth = $shared['auth'] ?? null;
        $sharedPrincipal = is_object($auth) && method_exists($auth, 'principal') ? $auth->principal() : null;
        $payload = [
            'template' => $template,
            'page' => $data,
            'sharedAuthAuthenticated' => is_object($auth) && method_exists($auth, 'isAuthenticated') ? $auth->isAuthenticated() : null,
            'sharedAuthPrincipalName' => is_object($sharedPrincipal) ? ($sharedPrincipal->name ?? null) : null,
        ];
        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
    }
}
