<?php

declare(strict_types=1);

use Kaly\Core\App;

require dirname(__DIR__) . '/vendor/autoload.php';

App::default(dirname(__DIR__))->run();
