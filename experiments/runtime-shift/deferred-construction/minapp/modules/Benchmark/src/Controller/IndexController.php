<?php

declare(strict_types=1);

namespace Benchmark\Controller;

use Kaly\View\View;

final class IndexController
{
    public function index(): string
    {
        return 'ok';
    }

    public function view(): View
    {
        return new View('benchmark');
    }
}
