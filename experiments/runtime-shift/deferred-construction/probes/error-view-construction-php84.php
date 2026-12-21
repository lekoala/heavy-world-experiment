<?php
declare(strict_types=1);
require $argv[1];

use Kaly\Core\App;
use Kaly\Core\ErrorViewInterface;
use Kaly\Core\HttpContext;
use Kaly\Core\ViewResponder;
use Kaly\Di\Injector;
use Kaly\View\View;

foreach (['/tmp/vendor-84-base/autoload.php','/tmp/vendor-lazy/autoload.php','/tmp/vendor-84-proxy/autoload.php'] as $autoload) {
    if ($argv[1] !== $autoload) {
        continue;
    }
}
$builds = 0;
$app = App::default('/tmp/minapp')->configure(static function ($di) use (&$builds): void {
    $di->factory(ViewResponder::class, static function ($container) use (&$builds): ViewResponder {
        $builds++;
        return (new Injector($container))->make(ViewResponder::class);
    });
    $di->instance(ErrorViewInterface::class, new class implements ErrorViewInterface {
        public function view(Throwable $exception, HttpContext $ctx, int $status): ?View
        {
            return null;
        }
    });
});
$app->boot();
echo $argv[1], ' builds=', $builds, "\n";
