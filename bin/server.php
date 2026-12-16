<?php

declare(strict_types=1);

use HeavyWorld\CrossProcess\CrossProcessManager;
use HeavyWorld\CrossProcess\MetricsRecorder;
use HeavyWorld\CrossProcess\Runtime;

require dirname(__DIR__) . '/vendor/autoload.php';

$runtimeFile = getenv('HWXP_RUNTIME');
if (!is_string($runtimeFile) || $runtimeFile === '') {
    http_response_code(500);
    echo 'HWXP_RUNTIME is required';
    return true;
}

$runtime = Runtime::load($runtimeFile);
$manager = new CrossProcessManager($runtime);
$connection = $manager->connection();
$connection['metrics']->phase = 'test';
$services = $manager->services($connection['db'], $connection['transactions']);
$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$method = (string) $_SERVER['REQUEST_METHOD'];
$countHttp = !str_starts_with($path, '/control/');
$start = microtime(true);

try {
    $result = route($path, $method, $manager, $services);
    if (is_string($result)) {
        header('Content-Type: text/html; charset=utf-8');
        echo $result;
    } else {
        header('Content-Type: application/json');
        echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
} catch (Throwable $error) {
    http_response_code(str_starts_with($path, '/control/fail-restoration') ? 500 : 400);
    header('Content-Type: application/json');
    echo json_encode(['error' => $error->getMessage(), 'type' => $error::class], JSON_UNESCAPED_SLASHES);
} finally {
    if ($countHttp) {
        MetricsRecorder::append($runtime, 'http_execution', [
            'path' => $path,
            'method' => $method,
            'durationMs' => round((microtime(true) - $start) * 1000, 3),
            'sqlCount' => $connection['metrics']->testSqlCount,
            'transactionSqlCount' => $connection['metrics']->transactionSqlCount,
        ]);
    }
}

return true;

/** @param array{catalog:HeavyWorld\Domain\ProductCatalog,customers:HeavyWorld\Domain\CustomerRegistry,inventory:HeavyWorld\Domain\Inventory,orders:HeavyWorld\Domain\OrderService} $services */
function route(string $path, string $method, CrossProcessManager $manager, array $services): array|string
{
    if ($path === '/') {
        return <<<'HTML'
<!doctype html>
<title>Heavy World cross-process experiment</title>
<h1>Heavy World</h1>
<nav>
  <a href="/ui/customers">Customers</a> |
  <a href="/api/products">Product catalogue</a> |
  <a href="/api/customer-orders?customerId=1">Customer order history</a> |
  <a href="/api/stock?productId=1&warehouseId=1">Stock availability</a>
</nav>
<h2>Create order</h2>
<form method="post" action="/ui/create-order"><button name="create" value="1">Create order</button></form>
<h2>Cancel first order</h2>
<form method="post" action="/ui/cancel-order"><button name="cancel" value="1">Cancel order 1</button></form>
<p><a href="/api/get-mutation">Mutation through GET</a></p>
HTML;
    }

    if ($path === '/ui/customers' && $method === 'GET') {
        return uiCustomers($services);
    }
    if ($path === '/ui/customer' && $method === 'GET') {
        return uiCustomer($services);
    }

    return match (true) {
        $path === '/api/products' && $method === 'GET' => ['products' => $services['catalog']->activeProducts()],
        $path === '/api/customer-orders' && $method === 'GET' => [
            'orders' => $services['orders']->ordersForCustomer(positiveInt($_GET['customerId'] ?? 1, 'customerId')),
        ],
        $path === '/api/stock' && $method === 'GET' => [
            'available' => $services['inventory']->available(
                positiveInt($_GET['productId'] ?? 1, 'productId'),
                positiveInt($_GET['warehouseId'] ?? 1, 'warehouseId'),
            ),
        ],
        $path === '/api/orders' && $method === 'POST' => createOrder($services),
        $path === '/api/orders/cancel' && $method === 'POST' => cancelOrder($services),
        $path === '/ui/create-order' && $method === 'POST' => createOrder($services),
        $path === '/ui/cancel-order' && $method === 'POST' => cancelOrder($services),
        $path === '/api/get-mutation' && $method === 'GET' => getMutation($services),
        $path === '/api/independent-mutation' && $method === 'POST' => $manager->mutateIndependent(),
        $path === '/api/failing-transaction' && $method === 'POST' => $manager->rollbackProbe(),
        $path === '/control/ensure-clean' && in_array($method, ['POST', 'GET'], true) => $manager->ensureClean(),
        $path === '/control/state' => $manager->state(),
        $path === '/control/perimeter' => $manager->perimeter(),
        $path === '/control/fail-restoration' && $method === 'POST' => $manager->failRestorationForProbe(),
        default => throw new RuntimeException('Unknown endpoint: ' . $method . ' ' . $path),
    };
}

/** @param array{orders:HeavyWorld\Domain\OrderService} $services @return array<string,mixed> */
function createOrder(array $services): array
{
    $input = input();
    $reference = (string) ($input['reference'] ?? ('http-' . bin2hex(random_bytes(5))));
    $orderId = $services['orders']->placeOrder(
        $reference,
        positiveInt($input['customerId'] ?? 1, 'customerId'),
        [[
            'productId' => positiveInt($input['productId'] ?? 1, 'productId'),
            'warehouseId' => positiveInt($input['warehouseId'] ?? 1, 'warehouseId'),
            'quantity' => positiveInt($input['quantity'] ?? 1, 'quantity'),
        ]],
    );
    return ['orderId' => $orderId, 'reference' => $reference];
}

/** @param array{orders:HeavyWorld\Domain\OrderService} $services @return array<string,mixed> */
function cancelOrder(array $services): array
{
    $input = input();
    $orderId = positiveInt($input['orderId'] ?? 1, 'orderId');
    $services['orders']->cancelOrder($orderId);
    return ['cancelled' => $orderId];
}

/** @param array{customers:HeavyWorld\Domain\CustomerRegistry} $services @return array<string,mixed> */
function getMutation(array $services): array
{
    $email = 'get-mutation-' . bin2hex(random_bytes(5)) . '@example.test';
    return ['customerId' => $services['customers']->register($email, 'GET mutation'), 'email' => $email];
}

/** @return array<string,mixed> */
function input(): array
{
    $body = (string) file_get_contents('php://input');
    if ($body !== '' && str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }
    return $_POST;
}

function positiveInt(mixed $value, string $name): int
{
    $number = (int) $value;
    if ($number < 1) {
        throw new RuntimeException($name . ' must be positive');
    }
    return $number;
}

/** @param array{customers:HeavyWorld\Domain\CustomerRegistry} $services */
function uiCustomers(array $services): string
{
    $rows = '';
    foreach ($services['customers']->all() as $customer) {
        $id = (int) $customer['id'];
        $rows .= '<li><a href="/ui/customer?id=' . $id . '">Customer ' . $id . '</a> '
            . htmlspecialchars((string) $customer['email'], ENT_QUOTES) . '</li>';
    }
    return '<!doctype html><title>Customers</title><h1>Customers</h1><ul>' . $rows . '</ul><p><a href="/">Home</a></p>';
}

/** @param array{orders:HeavyWorld\Domain\OrderService} $services */
function uiCustomer(array $services): string
{
    $customerId = positiveInt($_GET['id'] ?? 1, 'id');
    $rows = '';
    foreach ($services['orders']->ordersForCustomer($customerId) as $order) {
        $rows .= '<tr><td>' . htmlspecialchars((string) $order['reference'], ENT_QUOTES) . '</td><td>'
            . htmlspecialchars((string) $order['status'], ENT_QUOTES) . '</td></tr>';
    }
    return '<!doctype html><title>Customer ' . $customerId . '</title>'
        . '<h1>Customer ' . $customerId . '</h1>'
        . '<h2>Order history</h2><table><tbody>' . $rows . '</tbody></table>'
        . '<h2>Create order</h2><form method="post" action="/ui/create-order"><button name="create" value="1">Create order</button></form>'
        . '<p><a href="/ui/customers">All customers</a></p>';
}
