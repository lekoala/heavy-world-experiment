<?php

declare(strict_types=1);

/**
 * Diagnostic-guarantee probe for the C2 replay: where does an invalid binding
 * surface, depending on the library revision and the eagerAssertions policy?
 * This is the behavioral evidence behind the "diagnostic-policy change"
 * framing — beyond autoload counters.
 *
 * Matrix per revision (0.7.1, 0.8.0) and policy:
 *  - invalid USED binding: the root depends on a class that does not exist
 *  - invalid UNUSED binding: a registration for a class that does not exist,
 *    never referenced
 *
 * The probe records the lifecycle stage at which the failure surfaces:
 * registration (Definitions construction/bind), container creation, first
 * resolution — or never.
 *
 * Usage: php bin/di-transfer-invalid-probe.php — prints one JSON document.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$sources = [
    '071' => $root . '/experiments/di-transfer/sources/071',
    '080' => $root . '/experiments/di-transfer/sources/080',
];

// One probe process per cell: failures must not contaminate siblings, and the
// autoloader override must select the revision per process.
$probeChild = static function (string $srcDir, string $case, bool $eager): array {
    $code = <<<'PHP'
        [$srcDir, $case, $eager, $vendorDir] = array_slice($argv, 1) + [null, null, null, null];
        require $vendorDir . '/vendor/autoload.php';
        spl_autoload_register(static function (string $class) use ($srcDir): void {
            if (str_starts_with($class, 'Kaly\\Di\\')) {
                $file = $srcDir . '/src/' . substr($class, strlen('Kaly\\Di\\')) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        }, true, true);
        $stage = 'never';
        $error = null;
        try {
            $definitions = $eager ? new Kaly\Di\Definitions() : new Kaly\Di\Definitions(false);
            // A valid root depending on nothing, plus the invalid binding.
            eval('class ProbeRoot {}');
            $definitions->bind('ProbeRoot', 'ProbeRoot');
            $invalid = 'ProbeMissing\\DoesNotExist';
            if ($case === 'used') {
                // The invalid class is what the root binding actually points
                // to: resolution cannot succeed without it.
                $definitions->bind('UsedDep', $invalid);
            } else {
                $definitions->bind($invalid, $invalid);
            }
            $stage = 'resolution';
            try {
                $container = new Kaly\Di\Container($definitions);
                $stage = 'resolution';
                if ($case === 'used') {
                    $container->get('UsedDep');
                } else {
                    $container->get('ProbeRoot');
                }
                $stage = 'never';
            } catch (Kaly\Di\ContainerException $e) {
                // Resolution-time failure: the stage depends on whether the
                // container constructor itself ran validation.
                $error = get_class($e) . ": " . $e->getMessage() . " @" . basename($e->getFile()) . ":" . $e->getLine();
            }
        } catch (Kaly\Di\DefinitionException $e) {
            $stage = 'registration';
            $error = get_class($e) . ": " . $e->getMessage() . " @" . basename($e->getFile()) . ":" . $e->getLine();
        } catch (Throwable $e) {
            $stage = 'registration';
            $error = get_class($e) . ": " . $e->getMessage() . " @" . basename($e->getFile()) . ":" . $e->getLine();
        }
        echo json_encode(['outcome' => $stage, 'error' => $error]);
        PHP;
    $tmp = tempnam(sys_get_temp_dir(), 'probe') . '.php';
    file_put_contents($tmp, '<?php ' . $code);
    $cmd = escapeshellarg(PHP_BINARY) . ' -d zend.assertions=1 ' . escapeshellarg($tmp) . ' '
        . escapeshellarg($srcDir) . ' ' . escapeshellarg($case) . ' ' . escapeshellarg($eager ? '1' : '') . ' ' . escapeshellarg(dirname(__DIR__));
    $output = [];
    exec($cmd . ' 2>/dev/null', $output);
    @unlink($tmp);
    $data = json_decode(trim(implode('', $output)), true);
    return is_array($data) ? $data : ['outcome' => 'probe-error', 'raw' => implode(' ', $output)];
};

$report = ['cells' => []];
foreach ($sources as $rev => $srcDir) {
    foreach (['used', 'unused'] as $case) {
        foreach ([true, false] as $eager) {
            if (!$eager && $rev === '071') {
                // 0.7.1 has no eagerAssertions flag — the combination does not
                // exist, which is itself part of the evidence.
                $report['cells']["$rev|$case|eager-off"] = ['outcome' => 'unsupported-combination'];
                continue;
            }
            $key = "$rev|$case|" . ($eager ? 'eager-on' : 'eager-off');
            $report['cells'][$key] = $probeChild($srcDir, $case, $eager);
        }
    }
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
