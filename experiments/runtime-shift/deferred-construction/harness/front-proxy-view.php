<?php

declare(strict_types=1);

use Kaly\Core\App;
use Kaly\Http\Middleware\FileServer;
use Kaly\Http\Middleware\PreventSensitivePathAccess;
use Kaly\Http\ServerRequestFromGlobals;
use Kaly\Http\ResponseEmitterInterface;
use Kaly\View\RendererInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

$profileRequest = isset($_GET['xhprof']);
if ($profileRequest && function_exists('xhprof_enable')) {
    xhprof_enable(XHPROF_FLAGS_CPU | XHPROF_FLAGS_MEMORY);
}
function kalyCpu(array $r): float { return ($r["ru_utime.tv_sec"] + $r["ru_stime.tv_sec"]) * 1000 + ($r["ru_utime.tv_usec"] + $r["ru_stime.tv_usec"]) / 1000; }
$t0 = hrtime(true);
$r0 = getrusage();
$vendorRoot = '/vendor-proxy';
require $vendorRoot . '/autoload.php';
$t1 = hrtime(true);
try {
$app = App::default('/minapp')->configure(static function ($di): void {
    $di->instance(RendererInterface::class, new class implements RendererInterface {
        public function render(string $template, array $data = [], array $shared = []): string
        {
            return 'ok';
        }
    });
});
$t2 = hrtime(true);
$r2 = getrusage();
$app->boot();
$t3 = hrtime(true);
$r3 = getrusage();
$bootClasses = count(get_declared_classes()) + count(get_declared_interfaces());
$bootMemory = memory_get_usage();
$container = $app->container();
$request = (new ServerRequestFromGlobals(
    $container->get(ServerRequestFactoryInterface::class),
    $container->get(UriFactoryInterface::class),
    $container->get(UploadedFileFactoryInterface::class),
    $container->get(StreamFactoryInterface::class),
))->create();
$t4 = hrtime(true);
$response = $app->handle($request);
$t5 = hrtime(true);
$r1 = getrusage();
$profile = [
    'autoload' => ($t1 - $t0) / 1e6,
    'construct' => ($t2 - $t1) / 1e6,
    'boot' => ($t3 - $t2) / 1e6,
    'bootCpu' => kalyCpu($r3) - kalyCpu($r2),
    'request' => ($t4 - $t3) / 1e6,
    'handle' => ($t5 - $t4) / 1e6,
    'classesAfterBoot' => $bootClasses,
    'memoryAfterBootKb' => $bootMemory / 1024,
    'bootparts' => $GLOBALS['kaly_boot_profile'] ?? [],
    'defparts' => $GLOBALS['kaly_definitions_profile'] ?? [],
    'modparts' => $GLOBALS['kaly_modules_profile'] ?? [],
    'handlerparts' => $GLOBALS['kaly_handler_profile'] ?? [],
    'di' => $GLOBALS['kaly_di_resolve'] ?? [],
    'cpu' => kalyCpu($r1) - kalyCpu($r0),
];
$response = $response->withHeader('X-Kaly-Profile', json_encode($profile))->withHeader('X-Xhprof', function_exists('xhprof_enable') ? 'yes' : 'no')->withHeader('X-Assertions', (string) ini_get('zend.assertions'));
$container->get(ResponseEmitterInterface::class)->emit($response);
if (isset($_GET['opcache'])) {
    file_put_contents('/profiles/opcache.json', json_encode(opcache_get_status(false)));
}
if (isset($_GET['classes'])) {
    file_put_contents('/profiles/classes-' . getmypid() . '.txt', implode("\n", [...get_declared_classes(), ...get_declared_interfaces()]));
}
if ($profileRequest && function_exists('xhprof_disable')) {
    $xhprof = xhprof_disable();
    @mkdir('/profiles', 0777, true);
    file_put_contents('/profiles/' . getmypid() . '-' . hrtime(true) . '.json', json_encode($xhprof));
}

} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain');
    echo get_class($e), ': ', $e->getMessage(), "\n", $e->getTraceAsString();
}
