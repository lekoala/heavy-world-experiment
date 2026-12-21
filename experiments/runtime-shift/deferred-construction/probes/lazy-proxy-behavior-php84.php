<?php
declare(strict_types=1);
require '/tmp/vendor-84-proxy/autoload.php';

use Kaly\Core\HttpContext;
use Kaly\Core\ViewResponder;
use Kaly\I18n\Translator;
use Kaly\Router\Router;
use Kaly\View\View;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;

$builds = 0;
$factory = new Psr17Factory();
$reflection = new ReflectionClass(ViewResponder::class);
$proxy = $reflection->newLazyProxy(static function (object $object) use (&$builds, $factory): ViewResponder {
    $builds++;
    $renderer = new class implements \Kaly\View\RendererInterface {
        public function render(string $template, array $data = [], array $shared = []): string
        {
            return 'ok';
        }
    };
    return new ViewResponder(new Translator('en'), $factory, $factory, new Router([]), $renderer);
});
if (!$proxy instanceof ViewResponder) {
    throw new RuntimeException('proxy type mismatch');
}
if (!$reflection->isUninitializedLazyObject($proxy)) {
    throw new RuntimeException('proxy is not initially lazy');
}
$ctx = new HttpContext(new ServerRequest('GET', '/'));
for ($i = 0; $i < 2; $i++) {
    try {
        $proxy->respond(new View('missing'), $ctx);
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
if ($builds !== 1) {
    throw new RuntimeException('expected one initialization, got ' . $builds);
}
if ($reflection->isUninitializedLazyObject($proxy)) {
    throw new RuntimeException('proxy did not initialize');
}
echo "proxy-initialization-ok\n";
