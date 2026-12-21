<?php

declare(strict_types=1);

use Hibla\EventLoop\Loop;

use function Hibla\async;
use function Hibla\await;
use function Hibla\delay;
use Kaly\Core\App;
use Kaly\Core\HttpContext;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

$options = getopt('', ['driver::', 'out::']);
$driver = (string) ($options['driver'] ?? 'hibla');
if (!in_array($driver, ['pdo', 'hibla'], true)) {
    fwrite(STDERR, "usage: php bin/kaly-portability-isolation.php [--driver=hibla|pdo] [--out=file.json]\n");
    exit(2);
}
putenv('RS_KALY_DB_DRIVER=' . $driver);

$experiment = dirname(__DIR__) . '/experiments/real-site-concurrency';
require_once $experiment . '/pgsql-dsn.php';
$database = realSiteRuntimeDatabaseConfig();
putenv('RS_DB_HOST=' . $database['host']);
putenv('RS_DB_PORT=' . $database['port']);
putenv('RS_DB_NAME=' . $database['dbname']);
putenv('RS_DB_USER=' . $database['user']);
putenv('RS_DB_PASSWORD=' . $database['password']);
require $experiment . '/kaly-app/vendor/autoload.php';

$app = App::default($experiment . '/kaly-app');
$suspensions = [];
$app->middleware()->routed(new class($suspensions) implements MiddlewareInterface {
    /** @param array<string,int> $suspensions */
    public function __construct(
        private array &$suspensions,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $token = $request->getHeaderLine('X-Probe-Token');
        $this->suspensions[$token] = ($this->suspensions[$token] ?? 0) + 1;
        await(delay(0.001));
        $response = $handler->handle($request);
        await(delay(0.001));
        $this->suspensions[$token] = ($this->suspensions[$token] ?? 0) + 1;
        return $response;
    }
});
$app->boot();

$requests = [
    'a' => (new ServerRequest('GET', '/isolate/alpha'))->withHeader('Accept-Language', 'fr')->withHeader('X-Probe-Token', 'a'),
    'b' => (new ServerRequest('GET', '/isolate/beta'))->withHeader('Accept-Language', 'en')->withHeader('X-Probe-Token', 'b'),
];
$promises = [];
foreach ($requests as $label => $request) {
    $promises[$label] = async(static fn() => $app->handle($request));
}
Loop::run();
$responses = [];
foreach ($promises as $label => $promise) {
    if (!$promise->isFulfilled()) {
        $reason = $promise->isRejected() ? $promise->reason : 'not settled';
        throw new RuntimeException('probe fiber did not fulfill: ' . $label . ' — ' . (is_scalar($reason) ? (string) $reason : get_debug_type($reason)));
    }
    $responses[$label] = $promise->value;
}

$decoded = [];
foreach ($responses as $label => $response) {
    $decoded[$label] = json_decode((string) $response->getBody(), true);
}
$a = $decoded['a'] ?? [];
$b = $decoded['b'] ?? [];
$checks = [
    'responsesPresent' => count($responses) === 2 && isset($a['page'], $b['page']),
    'deliberateSuspensionsExact' => ($suspensions['a'] ?? 0) === 2 && ($suspensions['b'] ?? 0) === 2,
    'tokensIsolated' => ($a['page']['token'] ?? null) === 'alpha' && ($b['page']['token'] ?? null) === 'beta',
    'httpContextsDistinct' => ($a['page']['requestId'] ?? null) !== ($b['page']['requestId'] ?? null),
    'authenticationIsolated' => ($a['page']['principalName'] ?? null) === 'principal-alpha'
        && ($b['page']['principalName'] ?? null) === 'principal-beta'
        && ($a['page']['permissionAllowed'] ?? false) === true
        && ($b['page']['permissionAllowed'] ?? false) === true,
    'templateSharedAuthIsolated' => ($a['sharedAuthPrincipalName'] ?? null) === 'principal-alpha'
        && ($b['sharedAuthPrincipalName'] ?? null) === 'principal-beta',
    'localesIsolated' => ($a['page']['locale'] ?? null) === 'fr' && ($b['page']['locale'] ?? null) === 'en',
    'routerParamsIsolated' => ($a['page']['routeAction'] ?? null) === 'isolate'
        && ($b['page']['routeAction'] ?? null) === 'isolate'
        && ($a['page']['routeModule'] ?? null) === 'Benchmark'
        && ($b['page']['routeModule'] ?? null) === 'Benchmark',
    'sessionsIsolated' => ($a['page']['sessionOwner'] ?? null) === 'alpha' && ($b['page']['sessionOwner'] ?? null) === 'beta',
    'transactionHandlesPinned' => ($a['page']['transactionProbe']['firstBackendPid'] ?? 0) > 0
        && ($a['page']['transactionProbe']['firstBackendPid'] ?? null) === ($a['page']['transactionProbe']['secondBackendPid'] ?? null)
        && ($b['page']['transactionProbe']['firstBackendPid'] ?? 0) > 0
        && ($b['page']['transactionProbe']['firstBackendPid'] ?? null) === ($b['page']['transactionProbe']['secondBackendPid'] ?? null),
];
if ($driver === 'hibla') {
    $checks['concurrentTransactionsUseDistinctBackends'] = ($a['page']['transactionProbe']['firstBackendPid'] ?? 0) !== ($b['page']['transactionProbe']['firstBackendPid'] ?? 0);
}
$artifact = [
    'suite' => 'kaly-portability-isolation',
    'generatedAt' => gmdate(DATE_ATOM),
    'driver' => $driver,
    'correct' => !in_array(false, $checks, true),
    'checks' => $checks,
    'responses' => $decoded,
];
$json = json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if (isset($options['out']) && is_string($options['out'])) {
    file_put_contents($options['out'], $json . "\n");
}
echo $json, "\n";
exit($artifact['correct'] ? 0 : 1);
