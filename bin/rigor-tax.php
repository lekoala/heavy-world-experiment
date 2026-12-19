<?php

declare(strict_types=1);

use HeavyWorld\RigorTax\Fs\ContractMinimal;
use HeavyWorld\RigorTax\Fs\KalyHelpers;
use HeavyWorld\RigorTax\Fs\NativeAtomic;
use HeavyWorld\RigorTax\Fs\NativeChecked;
use HeavyWorld\RigorTax\Fs\NativeDirect;
use HeavyWorld\RigorTax\Fs\SymfonyFilesystem;
use HeavyWorld\RigorTax\Support\RigorInputError;
use HeavyWorld\RigorTax\Support\ShortWriteProbeStreamWrapper;
use HeavyWorld\RigorTax\Typed\BoundaryStrictVariant;
use HeavyWorld\RigorTax\Typed\DefensiveEverywhereVariant;
use HeavyWorld\RigorTax\Typed\DirectVariant;
use HeavyWorld\RigorTax\Typed\LocalHelpersVariant;
use HeavyWorld\RigorTax\Typed\PhpdocShapeVariant;
use HeavyWorld\RigorTax\Typed\SharedAssertVariant;
use HeavyWorld\RigorTax\Typed\SharedTypesPermissiveVariant;
use HeavyWorld\RigorTax\Typed\SuppressingInternalVariant;

require __DIR__ . '/../vendor/autoload.php';
foreach (glob(__DIR__ . '/../experiments/rigor-tax/src/Support/*.php') ?: [] as $file) {
    require_once $file;
}
foreach (glob(__DIR__ . '/../experiments/rigor-tax/src/Typed/*.php') ?: [] as $file) {
    require_once $file;
}
foreach (glob(__DIR__ . '/../experiments/rigor-tax/src/Fs/*.php') ?: [] as $file) {
    require_once $file;
}

$options = getopt('', ['out::', 'records::', 'iterations::', 'probe']);
$probe = array_key_exists('probe', $options);
$recordCount = max(5, (int)($options['records'] ?? ($probe ? 20 : 100)));
$typedIterations = max(20, (int)($options['iterations'] ?? ($probe ? 200 : 1500)));
$out = (string)($options['out'] ?? __DIR__ . '/../benchmarks/results/rigor-tax.json');

$typedVariants = [
    'direct' => [
        'class' => DirectVariant::class,
        'guarantees' => ['semantic' => 'none-explicit', 'contractual' => 'none-runtime', 'instrumental' => 'weak'],
        'boundaryFit' => ['untrusted-external' => 'insufficient', 'internal-established' => 'minimal-but-unverified'],
    ],
    'phpdoc-shape' => [
        'class' => PhpdocShapeVariant::class,
        'guarantees' => ['semantic' => 'none-runtime', 'contractual' => 'declared-upstream', 'instrumental' => 'strong-if-contract-true'],
        'boundaryFit' => ['untrusted-external' => 'contract-not-established', 'internal-established' => 'minimal-sufficient'],
    ],
    'suppressing-internal' => [
        'class' => SuppressingInternalVariant::class,
        'guarantees' => ['semantic' => 'none-runtime', 'contractual' => 'assumed-upstream', 'instrumental' => 'suppressed-with-documented-assumption'],
        'boundaryFit' => ['untrusted-external' => 'unjustified-suppression', 'internal-established' => 'minimal-if-assumption-documented'],
    ],
    'boundary-strict' => [
        'class' => BoundaryStrictVariant::class,
        'guarantees' => ['semantic' => 'positive-input-invariant', 'contractual' => 'validated-once', 'instrumental' => 'strong-after-validation'],
        'boundaryFit' => ['untrusted-external' => 'sufficient', 'internal-established' => 'possibly-duplicate'],
    ],
    'defensive-everywhere' => [
        'class' => DefensiveEverywhereVariant::class,
        'guarantees' => ['semantic' => 'positive-input-invariant', 'contractual' => 'revalidated-per-consumer', 'instrumental' => 'strong-after-each-check'],
        'boundaryFit' => ['untrusted-external' => 'sufficient-but-late-and-repeated', 'internal-established' => 'redundant'],
    ],
    'shared-assert' => [
        'class' => SharedAssertVariant::class,
        'guarantees' => ['semantic' => 'positive-input-invariant', 'contractual' => 'asserted-once-as-invariant', 'instrumental' => 'strong-through-helper-contract'],
        'boundaryFit' => ['untrusted-external' => 'detects-but-reports-invariant-not-user-violation', 'internal-established' => 'appropriate-for-invariant'],
    ],
    'shared-types-permissive' => [
        'class' => SharedTypesPermissiveVariant::class,
        'guarantees' => ['semantic' => 'not-validated', 'contractual' => 'permissive-fallback', 'instrumental' => 'strong-for-fallback-contract'],
        'boundaryFit' => ['untrusted-external' => 'accepts-invalid-input-by-design', 'internal-established' => 'unnecessary-fallback-work'],
    ],
    'local-helpers' => [
        'class' => LocalHelpersVariant::class,
        'guarantees' => ['semantic' => 'positive-input-invariant', 'contractual' => 'validated-once', 'instrumental' => 'strong-through-local-helper-contract'],
        'boundaryFit' => ['untrusted-external' => 'sufficient', 'internal-established' => 'possibly-duplicate'],
    ],
];

$fsVariants = [
    'native-direct' => [
        'class' => NativeDirect::class,
        'guarantees' => [
            'falseWriteDetection' => 'no-ignored-return',
            'shortWriteDetection' => 'api-false-on-incomplete-but-return-ignored',
            'atomicVisibility' => 'no',
            'writerCoordination' => 'no',
            'crashDurability' => 'not-established',
        ],
    ],
    'native-checked' => [
        'class' => NativeChecked::class,
        'guarantees' => [
            'falseWriteDetection' => 'yes',
            'shortWriteDetection' => 'yes-api-false-on-incomplete-plus-length-compared',
            'atomicVisibility' => 'no',
            'writerCoordination' => 'no',
            'crashDurability' => 'not-established',
        ],
    ],
    'native-atomic' => [
        'class' => NativeAtomic::class,
        'guarantees' => [
            'falseWriteDetection' => 'yes',
            'shortWriteDetection' => 'yes-api-false-on-incomplete-plus-length-compared',
            'atomicVisibility' => 'yes-same-filesystem-rename',
            'writerCoordination' => 'no',
            'crashDurability' => 'not-established-no-fsync',
        ],
    ],
    'kaly-helpers' => [
        'class' => KalyHelpers::class,
        'guarantees' => [
            'falseWriteDetection' => 'yes',
            'shortWriteDetection' => 'yes-api-false-on-incomplete-plus-length-compared',
            'atomicVisibility' => 'no-for-Fs::putFile',
            'writerCoordination' => 'no-general-helper',
            'crashDurability' => 'not-established',
        ],
    ],
    'symfony-filesystem' => [
        'class' => SymfonyFilesystem::class,
        'guarantees' => [
            'falseWriteDetection' => 'yes-false-checked',
            'shortWriteDetection' => 'yes-api-false-on-incomplete-in-php-8.4.15-no-explicit-length-comparison',
            'atomicVisibility' => 'yes-for-dumpFile-tempnam-plus-rename',
            'writerCoordination' => 'append-lock-only-cooperative',
            'crashDurability' => 'not-established-no-fsync',
        ],
    ],
    'contract-minimal' => [
        'class' => ContractMinimal::class,
        'guarantees' => [
            'falseWriteDetection' => 'yes',
            'shortWriteDetection' => 'yes-api-false-on-incomplete-plus-length-compared',
            'atomicVisibility' => 'only-for-concurrently-visible-replacement-contexts',
            'writerCoordination' => 'no-general-claim',
            'crashDurability' => 'not-established',
        ],
    ],
];

$started = microtime(true);
$typed = runTypedMatrix($typedVariants, $recordCount, $typedIterations);
$filesystem = runFilesystemMatrix($fsVariants, $probe);

$artifact = [
    'schemaVersion' => 1,
    'experiment' => 'rigor-tax',
    'suiteIdentity' => 'rigor-tax-feasibility-prototype-v1',
    'generatedAt' => gmdate('c'),
    'phpVersion' => PHP_VERSION,
    'operatingSystem' => PHP_OS_FAMILY . ' / ' . PHP_OS,
    'zendAssertions' => ini_get('zend.assertions'),
    'opcacheCli' => extension_loaded('Zend OPcache') ? (bool)ini_get('opcache.enable_cli') : false,
    'pcntlAvailable' => extension_loaded('pcntl'),
    'dependencyRevisions' => composerDependencyRevisions(),
    'profile' => [
        'probe' => $probe,
        'records' => $recordCount,
        'typedIterations' => $typedIterations,
    ],
    'typed' => $typed,
    'filesystem' => $filesystem,
    'measurementNotes' => [
        'runtimeNarrowingCost' => 'secondary evidence; correctness and complexity are primary; narrowing operation counts are deterministic structural counts per batch, not profiler events',
        'complexityMetric' => 'heuristic source counts: lines, branch-like tokens, methods and call-like tokens in the variant implementation file',
        'diagnosticRelevance' => 'diagnostic counts are raw analyzer output; relevance is interpreted in the experiment report rather than inferred mechanically',
        'filesystemConcurrency' => 'finite adversarial local probes demonstrate possible outcomes, not universal incidence rates',
    ],
    'wallMs' => round((microtime(true) - $started) * 1000, 3),
];

if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0777, true);
}
file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo $out, "\n";

/** @param array<string,array<string,mixed>> $variants */
function runTypedMatrix(array $variants, int $recordCount, int $iterations): array
{
    $validRecords = typedRecords($recordCount);
    $cases = typedDefectCases($validRecords);
    $rows = [];
    $performance = [];
    $validDigests = [];

    foreach ($variants as $name => $variant) {
        $class = $variant['class'];
        $caseRows = [];
        foreach ($cases as $caseName => $case) {
            $observed = executeTyped($class, $case['records']);
            $caseRows[] = [
                'case' => $caseName,
                'injectedDefect' => $case['defect'],
                'violationKind' => $case['violationKind'],
                'outcome' => $observed['outcome'],
                'stage' => $observed['stage'],
                'warnings' => $observed['warnings'],
                'exception' => $observed['exception'],
                'detected' => in_array($observed['outcome'], ['rejected-contract', 'php-incidental-error'], true),
            ];
        }

        $valid = executeTyped($class, $validRecords);
        $digest = canonicalDigest($valid['result']);
        $validDigests[$name] = $digest;
        $typedClasses[$name] = $class;

        $rows[$name] = [
            'guarantees' => $variant['guarantees'],
            'boundaryFit' => $variant['boundaryFit'],
            'sourceComplexity' => sourceMetrics(sourceFileForClass($class)),
            'runtimeNarrowingCallsPerBatch' => method_exists($class, 'narrowingCalls') ? $class::narrowingCalls($recordCount) : 0,
            'validOutcome' => $valid['outcome'],
            'validDigest' => $digest,
            'cases' => $caseRows,
        ];
    }

    foreach (measureTypedBatch($typedClasses, $validRecords, $iterations) as $name => $timing) {
        $performance[$name] = $timing + [
            'runtimeNarrowingCallsPerBatch' => $rows[$name]['runtimeNarrowingCallsPerBatch'],
        ];
    }

    return [
        'trustModels' => [
            'untrusted-external' => 'input shape and business sign constraints are not established before processing',
            'internal-established' => 'the input contract is already established upstream; injected defects represent a contract breach rather than ordinary user input',
        ],
        'canonicalValidDigests' => $validDigests,
        'canonicalEquivalence' => count(array_unique($validDigests)) === 1 ? 'equivalent' : 'divergent',
        'variants' => $rows,
        'performance' => $performance,
        'staticAnalysis' => magoAnalysisSummary(__DIR__ . '/../experiments/rigor-tax/src', 'Typed'),
    ];
}

/** @return list<array<string,mixed>> */
function typedRecords(int $count): array
{
    $records = [];
    for ($i = 1; $i <= $count; $i++) {
        $records[] = [
            'sku' => sprintf('sku-%04d', $i),
            'quantity' => ($i % 5) + 1,
            'unitPrice' => 500 + (($i * 37) % 400),
        ];
    }

    return $records;
}

/** @param list<array<string,mixed>> $valid @return array<string,array<string,mixed>> */
function typedDefectCases(array $valid): array
{
    $mutate = function (callable $fn) use ($valid): array {
        $records = json_decode(json_encode($valid, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $fn($records);
        return $records;
    };

    return [
        'valid' => [
            'records' => $valid,
            'defect' => 'none',
            'violationKind' => 'none',
        ],
        'missing-quantity' => [
            'records' => $mutate(function (array &$records): void {
                unset($records[0]['quantity']);
            }),
            'defect' => 'required key absent',
            'violationKind' => 'contractual',
        ],
        'null-quantity' => [
            'records' => $mutate(function (array &$records): void {
                $records[0]['quantity'] = null;
            }),
            'defect' => 'required integer is null',
            'violationKind' => 'contractual',
        ],
        'numeric-string-quantity' => [
            'records' => $mutate(function (array &$records): void {
                $records[0]['quantity'] = '2';
            }),
            'defect' => 'integer represented as numeric string',
            'violationKind' => 'contractual-representation',
        ],
        'negative-quantity' => [
            'records' => $mutate(function (array &$records): void {
                $records[0]['quantity'] = -1;
            }),
            'defect' => 'negative quantity',
            'violationKind' => 'semantic',
        ],
        'wrong-sku-type' => [
            'records' => $mutate(function (array &$records): void {
                $records[0]['sku'] = 42;
            }),
            'defect' => 'sku represented as integer',
            'violationKind' => 'contractual',
        ],
        'empty-sku' => [
            'records' => $mutate(function (array &$records): void {
                $records[0]['sku'] = '';
            }),
            'defect' => 'empty sku',
            'violationKind' => 'semantic-contractual',
        ],
        'record-not-map' => [
            'records' => $mutate(function (array &$records): void {
                $records[0] = ['sku-0001', 2, 500];
            }),
            'defect' => 'record is a list rather than a map',
            'violationKind' => 'contractual-shape',
        ],
    ];
}

/** @param class-string $class @param list<mixed> $records */
function executeTyped(string $class, array $records): array
{
    $warnings = [];
    set_error_handler(function (int $type, string $message) use (&$warnings): bool {
        if (($type & error_reporting()) !== 0) {
            $warnings[] = $message;
        }
        return true;
    });

    try {
        $result = $class::process($records);
        return [
            'outcome' => count($warnings) === 0 ? 'accepted' : 'accepted-with-warnings',
            'stage' => 'none',
            'warnings' => count($warnings),
            'warningMessages' => array_slice($warnings, 0, 3),
            'exception' => null,
            'result' => $result,
        ];
    } catch (RigorInputError $e) {
        return [
            'outcome' => 'rejected-contract',
            'stage' => $e->stage,
            'warnings' => count($warnings),
            'warningMessages' => array_slice($warnings, 0, 3),
            'exception' => $e::class,
            'result' => null,
        ];
    } catch (TypeError $e) {
        return [
            'outcome' => 'php-incidental-error',
            'stage' => 'php-runtime',
            'warnings' => count($warnings),
            'warningMessages' => array_slice($warnings, 0, 3),
            'exception' => $e::class,
            'result' => null,
        ];
    } catch (Throwable $e) {
        return [
            'outcome' => 'php-incidental-error',
            'stage' => 'php-runtime',
            'warnings' => count($warnings),
            'warningMessages' => array_slice($warnings, 0, 3),
            'exception' => $e::class,
            'result' => null,
        ];
    } finally {
        restore_error_handler();
    }
}

/** @param array<string,class-string> $classes @param list<array<string,mixed>> $records @return array<string,array<string,mixed>> */
function measureTypedBatch(array $classes, array $records, int $iterations): array
{
    $digests = [];
    foreach ($classes as $name => $class) {
        $digests[$name] = canonicalDigest($class::process($records));
    }

    $samples = [];
    for ($round = 0; $round < 5; $round++) {
        $elapsedNs = array_fill_keys(array_keys($classes), 0);
        for ($i = 0; $i < $iterations; $i++) {
            $ordered = $i % 2 === 1 ? array_reverse($classes, true) : $classes;
            foreach ($ordered as $name => $class) {
                $start = hrtime(true);
                $result = $class::process($records);
                $elapsedNs[$name] += hrtime(true) - $start;
            }
        }
        foreach ($elapsedNs as $name => $elapsed) {
            $samples[$name][] = $elapsed / 1000 / $iterations;
        }
    }

    $rows = [];
    foreach ($classes as $name => $_class) {
        sort($samples[$name]);
        $medianMicroseconds = $samples[$name][2];
        $rows[$name] = [
            'iterations' => $iterations,
            'rounds' => 5,
            'microsecondsPerBatch' => round($medianMicroseconds, 3),
            'sampleMicrosecondsPerBatch' => array_map(fn(float $value): float => round($value, 3), $samples[$name]),
            'ordering' => 'round-robin one batch per variant per iteration, alternating forward/reverse order; median of five rounds',
            'canonicalDigest' => $digests[$name],
        ];
    }

    return $rows;
}

function canonicalDigest(mixed $result): ?string
{
    if (!is_array($result)) {
        return null;
    }

    return hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));
}

/** @param array<string,array<string,mixed>> $variants */
function runFilesystemMatrix(array $variants, bool $probe): array
{
    return [
        'consumerContracts' => [
            'process-temp' => 'process-owned temporary file; no concurrent reader; loss bounded by process lifetime',
            'completed-artifact' => 'report consumed only after writer process completion; complete write required, atomic visibility not required',
            'shared-cache' => 'workers may read while another worker replaces the file; atomic visibility required',
            'live-config' => 'configuration may be read during replacement; atomic visibility required',
            'critical-state' => 'loss after crash is outside this prototype; compared mechanisms do not establish full crash durability',
        ],
        'variants' => filesystemVariantMetadata($variants),
        'operationFaults' => filesystemOperationFaults($variants),
        'shortWriteApiProbe' => shortWriteApiProbe(),
        'mkdirRaceProbes' => filesystemMkdirRaceProbes($variants),
        'writeRuntime' => filesystemWriteRuntime($variants, $probe ? 80 : 300),
        'visibilityProbes' => filesystemVisibilityProbes($probe ? 0.25 : 0.65),
        'interruptionProbes' => filesystemInterruptionProbes($probe ? 1 : 3),
        'lostUpdateProbes' => filesystemLostUpdateProbes($probe),
        'dependencyInitialization' => dependencyInitializationProbes(),
        'staticAnalysis' => magoAnalysisSummary(__DIR__ . '/../experiments/rigor-tax/src', 'Fs'),
    ];
}

/** @param array<string,array<string,mixed>> $variants */
function filesystemVariantMetadata(array $variants): array
{
    $rows = [];
    foreach ($variants as $name => $variant) {
        $class = $variant['class'];
        $rows[$name] = [
            'guarantees' => $variant['guarantees'],
            'sourceComplexity' => sourceMetrics(sourceFileForClass($class)),
            'operationsProvided' => [
                'read' => method_exists($class, 'read'),
                'write' => method_exists($class, 'write'),
                'append' => method_exists($class, 'append'),
                'mkdir' => method_exists($class, 'mkdir'),
                'remove' => method_exists($class, 'remove'),
            ],
        ];
    }

    $rows['kaly-helpers']['externalImplementation'] = packageImplementationMetrics(
        'lekoala/kaly',
        'vendor/lekoala/kaly',
        'src/Util/Fs.php',
        ['lekoala/kaly', 'psr/clock', 'psr/http-server-handler', 'psr/http-server-middleware', 'symfony/polyfill-php84'],
    );
    $rows['symfony-filesystem']['externalImplementation'] = packageImplementationMetrics(
        'symfony/filesystem',
        'vendor/symfony/filesystem',
        'Filesystem.php',
        ['symfony/filesystem'],
    );

    return $rows;
}

/** @param list<string> $marginalPackages @return array<string,mixed> */
function packageImplementationMetrics(string $package, string $vendorPath, string $primaryFile, array $marginalPackages): array
{
    $root = dirname(__DIR__) . '/' . $vendorPath;
    $bytes = 0;
    $files = 0;
    $phpFiles = 0;
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $files++;
            $bytes += $file->getSize();
            if (str_ends_with($file->getFilename(), '.php')) {
                $phpFiles++;
            }
        }
    }

    $primaryPath = $root . '/' . $primaryFile;

    return [
        'package' => $package,
        'primaryFile' => $primaryFile,
        'primaryFileLines' => is_file($primaryPath) ? count(file($primaryPath) ?: []) : null,
        'packageFiles' => $files,
        'packagePhpFiles' => $phpFiles,
        'packageBytes' => $bytes,
        'marginalPackagesIntroducedInThisRepository' => $marginalPackages,
        'maintenancePosition' => 'external dependency complexity, not application-owned complexity; install size is not equivalent to owned maintenance cost',
    ];
}

/** @param array<string,array<string,mixed>> $variants */
function filesystemOperationFaults(array $variants): array
{
    $rows = [];
    $permissionsAreEffective = !function_exists('posix_geteuid') || posix_geteuid() !== 0;
    foreach ($variants as $name => $variant) {
        $class = $variant['class'];
        $rows[$name] = [
            'read-missing' => probeFilesystemCall($class, 'read', function (string $class, string $dir): mixed {
                return $class::read($dir . '/missing.txt');
            }),
            'write-missing-parent' => probeFilesystemCall($class, 'write', function (string $class, string $dir): mixed {
                $class::write($dir . '/missing-parent/file.txt', 'data');
                return is_file($dir . '/missing-parent/file.txt') ? 'written' : 'absent';
            }),
            'append-missing-parent' => probeFilesystemCall($class, 'append', function (string $class, string $dir): mixed {
                $class::append($dir . '/missing-parent/file.txt', 'data');
                return is_file($dir . '/missing-parent/file.txt') ? 'written' : 'absent';
            }),
            'mkdir-existing' => probeFilesystemCall($class, 'mkdir', function (string $class, string $dir): mixed {
                $path = $dir . '/existing';
                mkdir($path);
                $class::mkdir($path);
                return is_dir($path) ? 'exists' : 'missing';
            }),
            'remove-missing' => probeFilesystemCall($class, 'remove', function (string $class, string $dir): mixed {
                $class::remove($dir . '/missing');
                return 'completed';
            }),
            'remove-tree' => probeFilesystemCall($class, 'remove', function (string $class, string $dir): mixed {
                $path = $dir . '/tree';
                mkdir($path . '/child', 0777, true);
                file_put_contents($path . '/child/file.txt', 'data');
                $class::remove($path);
                return file_exists($path) ? 'still-present' : 'removed';
            }),
            'write-through-symlink' => probeFilesystemCall($class, 'write', function (string $class, string $dir): mixed {
                $target = $dir . '/target.txt';
                $link = $dir . '/link.txt';
                file_put_contents($target, 'old');
                symlink(basename($target), $link);
                $class::write($link, 'new');
                return [
                    'targetContent' => file_get_contents($target),
                    'linkRemainsSymlink' => is_link($link),
                    'linkPathIsRegularFile' => is_file($link) && !is_link($link),
                ];
            }),
            'write-in-unwritable-directory' => $permissionsAreEffective ? probeFilesystemCall($class, 'write', function (string $class, string $dir): mixed {
                $locked = $dir . '/locked';
                mkdir($locked);
                chmod($locked, 0500);
                try {
                    $class::write($locked . '/new.txt', 'data');
                    return is_file($locked . '/new.txt') ? 'written' : 'absent';
                } finally {
                    chmod($locked, 0700);
                }
            }) : ['outcome' => 'skipped-root-user', 'warnings' => 0, 'exception' => null, 'value' => null],
            'remove-in-unwritable-directory' => $permissionsAreEffective ? probeFilesystemCall($class, 'remove', function (string $class, string $dir): mixed {
                $locked = $dir . '/locked';
                $victim = $locked . '/victim';
                mkdir($victim, 0777, true);
                chmod($locked, 0500);
                try {
                    $class::remove($victim);
                    return file_exists($victim) ? 'still-present' : 'removed';
                } finally {
                    chmod($locked, 0700);
                }
            }) : ['outcome' => 'skipped-root-user', 'warnings' => 0, 'exception' => null, 'value' => null],
        ];
    }

    return $rows;
}

/** @return array<string,mixed> */
function shortWriteApiProbe(): array
{
    $scheme = 'rigor-short-write';
    if (!in_array($scheme, stream_get_wrappers(), true)) {
        stream_wrapper_register($scheme, ShortWriteProbeStreamWrapper::class);
    }

    ShortWriteProbeStreamWrapper::$events = [];
    $warnings = [];
    set_error_handler(function (int $type, string $message) use (&$warnings): bool {
        if (($type & error_reporting()) !== 0) {
            $warnings[] = $message;
        }
        return true;
    });

    try {
        $result = file_put_contents($scheme . '://target', 'abcdef');
    } finally {
        restore_error_handler();
        stream_wrapper_unregister($scheme);
    }

    $event = ShortWriteProbeStreamWrapper::$events[0] ?? ['writeCalls' => 0, 'acceptedBytes' => 0];

    return [
        'payloadBytes' => 6,
        'firstWriteBudgetBytes' => 3,
        'writeCalls' => $event['writeCalls'],
        'acceptedBytesBeforeFailure' => $event['acceptedBytes'],
        'returnedFalse' => $result === false,
        'returnedByteCount' => is_int($result) ? $result : null,
        'warningCount' => count($warnings),
        'scope' => 'userland-stream API probe: establishes file_put_contents string-result behavior for a short write followed by refusal; it is not a physical disk-full injection',
    ];
}

/** @param array<string,array<string,mixed>> $variants */
function filesystemMkdirRaceProbes(array $variants): array
{
    if (!extension_loaded('pcntl')) {
        return ['skipped' => 'pcntl unavailable'];
    }

    $rows = [];
    foreach ($variants as $name => $variant) {
        $rows[$name] = mkdirRaceProbe($variant['class']);
    }

    return $rows;
}

/** @param class-string $class */
function mkdirRaceProbe(string $class): array
{
    $dir = sys_get_temp_dir() . '/rigor-mkdir-race-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $path = $dir . '/shared';
    $ready = $dir . '/ready';
    file_put_contents($ready, '');

    $workers = 4;
    $pids = [];
    for ($worker = 0; $worker < $workers; $worker++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            while (true) {
                clearstatcache(true, $ready);
                if (is_file($ready) && filesize($ready) > 0) {
                    break;
                }
                usleep(1000);
            }

            $warnings = [];
            set_error_handler(function (int $type, string $message) use (&$warnings): bool {
                if (($type & error_reporting()) !== 0) {
                    $warnings[] = $message;
                }
                return true;
            });
            try {
                $class::mkdir($path);
                $result = ['outcome' => 'completed', 'warnings' => count($warnings), 'exception' => null];
            } catch (Throwable $e) {
                $result = ['outcome' => 'rejected-runtime', 'warnings' => count($warnings), 'exception' => $e::class];
            } finally {
                restore_error_handler();
            }
            file_put_contents($dir . '/worker-' . $worker . '.json', json_encode($result));
            exit(0);
        }
        $pids[] = $pid;
    }

    file_put_contents($ready, 'go');
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $counts = [];
    $warnings = 0;
    $samples = [];
    for ($worker = 0; $worker < $workers; $worker++) {
        $result = json_decode((string)file_get_contents($dir . '/worker-' . $worker . '.json'), true, 512, JSON_THROW_ON_ERROR);
        $samples[] = $result;
        $counts[$result['outcome']] = ($counts[$result['outcome']] ?? 0) + 1;
        $warnings += $result['warnings'];
    }
    $exists = is_dir($path);
    cleanupFilesystemTree($dir);

    return [
        'workers' => $workers,
        'directoryExists' => $exists,
        'outcomeCounts' => $counts,
        'warningCount' => $warnings,
        'samples' => $samples,
    ];
}

/** @param class-string $class */
function probeFilesystemCall(string $class, string $operation, callable $call): array
{
    if (!method_exists($class, $operation)) {
        return ['outcome' => 'not-provided', 'warnings' => 0, 'exception' => null, 'value' => null];
    }

    $dir = sys_get_temp_dir() . '/rigor-fs-op-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $warnings = [];
    set_error_handler(function (int $type, string $message) use (&$warnings): bool {
        if (($type & error_reporting()) !== 0) {
            $warnings[] = $message;
        }
        return true;
    });

    try {
        $value = $call($class, $dir);
        $result = [
            'outcome' => count($warnings) === 0 ? 'completed' : 'completed-with-warnings',
            'warnings' => count($warnings),
            'warningMessages' => array_slice($warnings, 0, 2),
            'exception' => null,
            'value' => normalizeFilesystemValue($value),
        ];
    } catch (Throwable $e) {
        $result = [
            'outcome' => 'rejected-runtime',
            'warnings' => count($warnings),
            'warningMessages' => array_slice($warnings, 0, 2),
            'exception' => $e::class,
            'value' => null,
        ];
    } finally {
        restore_error_handler();
        cleanupFilesystemTree($dir);
    }

    return $result;
}

function normalizeFilesystemValue(mixed $value): mixed
{
    if (is_string($value) && strlen($value) > 80) {
        return 'string<' . strlen($value) . '>';
    }

    return $value;
}

/** @param array<string,array<string,mixed>> $variants */
function filesystemWriteRuntime(array $variants, int $iterations): array
{
    $payload = str_repeat('x', 4096);
    $targets = [];
    $dirs = [];
    $runtimeRoot = is_dir('/dev/shm') && is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();

    foreach ($variants as $name => $variant) {
        $class = $variant['class'];
        if (!method_exists($class, 'write')) {
            continue;
        }
        $dir = $runtimeRoot . '/rigor-fs-time-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $dirs[] = $dir;
        $targets[$name] = [$class, $dir . '/target.bin'];
    }

    $samples = [];
    try {
        foreach ($targets as $name => [$class, $path]) {
            writeFilesystemRuntimeTarget($name, $class, $path, $payload);
        }

        for ($round = 0; $round < 5; $round++) {
            $elapsedNs = array_fill_keys(array_keys($targets), 0);
            for ($i = 0; $i < $iterations; $i++) {
                $ordered = $i % 2 === 1 ? array_reverse($targets, true) : $targets;
                foreach ($ordered as $name => [$class, $path]) {
                    $start = hrtime(true);
                    writeFilesystemRuntimeTarget($name, $class, $path, $payload);
                    $elapsedNs[$name] += hrtime(true) - $start;
                }
            }
            foreach ($elapsedNs as $name => $elapsed) {
                $samples[$name][] = $elapsed / 1000 / $iterations;
            }
        }
    } finally {
        foreach ($dirs as $dir) {
            cleanupFilesystemTree($dir);
        }
    }

    $rows = [];
    foreach ($targets as $name => $_target) {
        sort($samples[$name]);
        $median = $samples[$name][2];
        $rows[$name] = [
            'iterations' => $iterations,
            'rounds' => 5,
            'payloadBytes' => strlen($payload),
            'microsecondsPerWrite' => round($median, 3),
            'sampleMicrosecondsPerWrite' => array_map(fn(float $value): float => round($value, 3), $samples[$name]),
            'context' => $name === 'contract-minimal' ? 'completed-artifact' : 'write-operation',
            'ordering' => 'round-robin one write per variant per iteration, alternating forward/reverse order; median of five rounds',
            'filesystem' => $runtimeRoot === '/dev/shm' ? 'tmpfs-runtime-cost-probe' : 'system-temporary-filesystem',
        ];
    }

    return $rows;
}

/** @param class-string $class */
function writeFilesystemRuntimeTarget(string $name, string $class, string $path, string $payload): void
{
    if ($name === 'contract-minimal') {
        $class::writeForContext($path, $payload, 'completed-artifact');
        return;
    }

    $class::write($path, $payload);
}

/** @return array<string,mixed> */
function dependencyInitializationProbes(): array
{
    $classes = [
        'kaly-fs' => 'Kaly\\Util\\Fs',
        'kaly-types' => 'Kaly\\Util\\Types',
        'kaly-assert' => 'Kaly\\Util\\Assert',
        'symfony-filesystem' => 'Symfony\\Component\\Filesystem\\Filesystem',
    ];
    $rows = [];
    foreach ($classes as $name => $class) {
        $samples = [];
        for ($i = 0; $i < 5; $i++) {
            $code = sprintf(
                'require %s; $s = hrtime(true); class_exists(%s); echo (string)(hrtime(true) - $s);',
                var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
                var_export($class, true),
            );
            $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null';
            $output = shell_exec($command);
            if (is_string($output) && ctype_digit(trim($output))) {
                $samples[] = ((int)trim($output)) / 1000;
            }
        }
        sort($samples);
        $rows[$name] = [
            'class' => $class,
            'samplesMicroseconds' => array_map(fn(float $value): float => round($value, 3), $samples),
            'medianMicroseconds' => isset($samples[2]) ? round($samples[2], 3) : null,
            'scope' => 'class autoload after Composer autoloader registration, fresh PHP process per sample',
        ];
    }

    return $rows;
}

function filesystemVisibilityProbes(float $duration): array
{
    if (!extension_loaded('pcntl')) {
        return ['skipped' => 'pcntl unavailable'];
    }

    $variants = [
        'native-direct' => fn(string $path, string $data) => NativeDirect::write($path, $data),
        'native-atomic' => fn(string $path, string $data) => NativeAtomic::write($path, $data),
        'kaly-helpers' => fn(string $path, string $data) => KalyHelpers::write($path, $data),
        'symfony-filesystem' => fn(string $path, string $data) => SymfonyFilesystem::write($path, $data),
        'contract-minimal-shared-cache' => fn(string $path, string $data) => ContractMinimal::writeForContext($path, $data, 'shared-cache'),
    ];

    $rows = [];
    foreach ($variants as $name => $write) {
        $rows[$name] = visibilityProbe($write, $duration);
    }

    return $rows;
}

function visibilityProbe(callable $write, float $duration): array
{
    $dir = sys_get_temp_dir() . '/rigor-visible-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $path = $dir . '/target.bin';
    $size = 128 * 1024;
    file_put_contents($path, str_repeat('A', $size));
    $resultFile = $dir . '/reader-result.json';

    $pid = pcntl_fork();
    if ($pid === 0) {
        $reads = 0;
        $partialLength = 0;
        $mixedContent = 0;
        $end = microtime(true) + $duration;
        while (microtime(true) < $end) {
            $content = @file_get_contents($path);
            if (!is_string($content)) {
                continue;
            }
            $reads++;
            if (strlen($content) !== $size) {
                $partialLength++;
            }
            if (str_contains($content, 'A') && str_contains($content, 'B')) {
                $mixedContent++;
            }
        }
        file_put_contents($resultFile, json_encode([
            'reads' => $reads,
            'partialLength' => $partialLength,
            'mixedContent' => $mixedContent,
        ]));
        exit(0);
    }

    $writes = 0;
    $end = microtime(true) + $duration;
    while (microtime(true) < $end) {
        $char = $writes % 2 === 0 ? 'B' : 'A';
        $write($path, str_repeat($char, $size));
        $writes++;
    }
    pcntl_waitpid($pid, $status);
    $reader = json_decode((string)file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);
    $reader['writes'] = $writes;
    $reader['payloadBytes'] = $size;
    $reader['durationSeconds'] = $duration;
    cleanupFilesystemTree($dir);

    return $reader;
}

function filesystemInterruptionProbes(int $repetitions): array
{
    if (!extension_loaded('pcntl')) {
        return ['skipped' => 'pcntl unavailable'];
    }

    $variants = [
        'native-direct' => fn(string $path, string $data) => NativeDirect::write($path, $data),
        'native-atomic' => fn(string $path, string $data) => NativeAtomic::write($path, $data),
        'kaly-helpers' => fn(string $path, string $data) => KalyHelpers::write($path, $data),
        'symfony-filesystem' => fn(string $path, string $data) => SymfonyFilesystem::write($path, $data),
        'contract-minimal-shared-cache' => fn(string $path, string $data) => ContractMinimal::writeForContext($path, $data, 'shared-cache'),
    ];

    $rows = [];
    foreach ($variants as $name => $write) {
        $samples = [];
        for ($i = 0; $i < $repetitions; $i++) {
            $samples[] = interruptionProbe($write);
        }
        $counts = [];
        foreach ($samples as $sample) {
            $counts[$sample['targetState']] = ($counts[$sample['targetState']] ?? 0) + 1;
        }
        $rows[$name] = [
            'repetitions' => $repetitions,
            'targetStateCounts' => $counts,
            'samples' => $samples,
        ];
    }

    return $rows;
}

function interruptionProbe(callable $write): array
{
    $dir = sys_get_temp_dir() . '/rigor-kill-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $path = $dir . '/target.bin';
    $ready = $dir . '/ready';
    file_put_contents($path, 'old');
    $newData = str_repeat('N', 32 * 1024 * 1024);

    $pid = pcntl_fork();
    if ($pid === 0) {
        file_put_contents($ready, 'ready');
        $write($path, $newData);
        exit(0);
    }

    while (true) {
        clearstatcache(true, $ready);
        if (is_file($ready)) {
            break;
        }
        usleep(1000);
    }
    usleep(1000);
    posix_kill($pid, SIGKILL);
    pcntl_waitpid($pid, $status);

    $content = is_file($path) ? file_get_contents($path) : false;
    $targetState = $content === false ? 'missing' : ($content === 'old' ? 'old-complete' : ($content === $newData ? 'new-complete' : 'partial-or-mixed'));
    $leftovers = [];
    foreach (scandir($dir) ?: [] as $base) {
        if (in_array($base, ['.', '..', 'target.bin', 'ready'], true)) {
            continue;
        }
        $file = $dir . '/' . $base;
        $leftovers[] = ['name' => $base, 'bytes' => is_file($file) ? filesize($file) : null];
    }
    $result = [
        'targetState' => $targetState,
        'targetBytes' => is_string($content) ? strlen($content) : null,
        'leftoverCount' => count($leftovers),
        'leftovers' => array_slice($leftovers, 0, 5),
    ];
    cleanupFilesystemTree($dir);

    return $result;
}

function filesystemLostUpdateProbes(bool $probe): array
{
    if (!extension_loaded('pcntl')) {
        return ['skipped' => 'pcntl unavailable'];
    }

    $workers = 4;
    $increments = $probe ? 30 : 60;
    $modes = [
        'unlocked-native-direct' => 'direct',
        'unlocked-native-atomic-replacement' => 'atomic',
        'unlocked-symfony-dumpfile' => 'symfony',
        'cooperative-flock-around-read-modify-write' => 'locked',
    ];

    $rows = [];
    foreach ($modes as $name => $mode) {
        $rows[$name] = lostUpdateProbe($mode, $workers, $increments) + [
            'workers' => $workers,
            'incrementsPerWorker' => $increments,
            'raceWindowMicroseconds' => 50,
        ];
    }

    return $rows;
}

function lostUpdateProbe(string $mode, int $workers, int $increments): array
{
    $dir = sys_get_temp_dir() . '/rigor-lost-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $path = $dir . '/counter.txt';
    $ready = $dir . '/ready';
    file_put_contents($path, '0');
    file_put_contents($ready, '');

    $pids = [];
    for ($worker = 0; $worker < $workers; $worker++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            while (true) {
                clearstatcache(true, $ready);
                if (is_file($ready) && filesize($ready) > 0) {
                    break;
                }
                usleep(1000);
            }
            for ($i = 0; $i < $increments; $i++) {
                incrementCounterFile($path, $mode);
            }
            exit(0);
        }
        $pids[] = $pid;
    }

    file_put_contents($ready, 'go');
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    $actual = (int)file_get_contents($path);
    $expected = $workers * $increments;
    cleanupFilesystemTree($dir);

    return [
        'expected' => $expected,
        'actual' => $actual,
        'lostUpdates' => $expected - $actual,
    ];
}

function incrementCounterFile(string $path, string $mode): void
{
    if ($mode === 'locked') {
        $handle = fopen($path, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Cannot open counter');
        }
        flock($handle, LOCK_EX);
        $value = (int)stream_get_contents($handle);
        usleep(50);
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, (string)($value + 1));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
        return;
    }

    $value = (int)file_get_contents($path);
    usleep(50);
    $next = (string)($value + 1);
    if ($mode === 'atomic') {
        NativeAtomic::write($path, $next);
        return;
    }
    if ($mode === 'symfony') {
        SymfonyFilesystem::write($path, $next);
        return;
    }

    NativeDirect::write($path, $next);
}

function cleanupFilesystemTree(string $path): void
{
    if (!file_exists($path) && !is_link($path)) {
        return;
    }
    if (!is_dir($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        cleanupFilesystemTree($path . '/' . $entry);
    }
    @rmdir($path);
}

/** @param class-string $class */
function sourceFileForClass(string $class): string
{
    $reflection = new ReflectionClass($class);
    $file = $reflection->getFileName();
    if (!is_string($file)) {
        throw new RuntimeException("No source file for {$class}");
    }

    return $file;
}

/** @return array<string,int> */
function sourceMetrics(string $file): array
{
    $source = (string)file_get_contents($file);
    $tokens = token_get_all($source);
    $branchTokens = [T_IF, T_ELSEIF, T_ELSE, T_CATCH, T_FINALLY, T_BOOLEAN_AND, T_BOOLEAN_OR, T_COALESCE];
    $branches = 0;
    $calls = 0;
    $methods = 0;
    foreach ($tokens as $index => $token) {
        if (!is_array($token)) {
            if ($token === '?') {
                $branches++;
            }
            continue;
        }
        if (in_array($token[0], $branchTokens, true)) {
            $branches++;
        }
        if ($token[0] === T_FUNCTION) {
            $methods++;
        }
        if ($token[0] === T_STRING) {
            $next = nextSignificantToken($tokens, $index);
            if ($next === '(') {
                $calls++;
            }
        }
    }

    return [
        'lines' => count(file($file) ?: []),
        'nonEmptyLines' => count(array_filter(file($file) ?: [], fn(string $line): bool => trim($line) !== '')),
        'methods' => $methods,
        'branchLikeTokens' => $branches,
        'callLikeTokens' => $calls,
    ];
}

/** @param array<int,mixed> $tokens */
function nextSignificantToken(array $tokens, int $index): mixed
{
    for ($i = $index + 1, $max = count($tokens); $i < $max; $i++) {
        $token = $tokens[$i];
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        return is_array($token) ? $token[1] : $token;
    }

    return null;
}

/** @return array<string,mixed> */
function magoAnalysisSummary(string $path, string $subdirectory): array
{
    $modes = [];
    foreach (['project-configured' => false, 'raw-skip-ignores' => true] as $mode => $skipIgnores) {
        $command = sprintf(
            'cd %s && vendor/bin/mago analyze %s %s--reporting-format json --minimum-fail-level note 2>/dev/null',
            escapeshellarg(dirname(__DIR__)),
            escapeshellarg($path),
            $skipIgnores ? '--skip-ignores ' : '',
        );
        $output = shell_exec($command);
        if (!is_string($output) || trim($output) === '') {
            $modes[$mode] = ['available' => false, 'reason' => 'mago produced no json output'];
            continue;
        }
        $decoded = json_decode($output, true);
        if (!is_array($decoded) || !isset($decoded['issues']) || !is_array($decoded['issues'])) {
            $modes[$mode] = ['available' => false, 'reason' => 'mago json output could not be decoded'];
            continue;
        }

        $files = [];
        $total = 0;
        foreach ($decoded['issues'] as $issue) {
            $file = null;
            $annotations = $issue['annotations'] ?? [];
            if (is_array($annotations) && isset($annotations[0]['span']['file_id']['path'])) {
                $fullPath = (string)$annotations[0]['span']['file_id']['path'];
                if (!str_contains($fullPath, '/' . $subdirectory . '/')) {
                    continue;
                }
                $file = basename($fullPath);
            }
            $file ??= 'unknown';
            $level = strtolower((string)($issue['level'] ?? 'unknown'));
            $code = (string)($issue['code'] ?? 'unknown');
            $files[$file] ??= ['total' => 0, 'levels' => [], 'codes' => []];
            $files[$file]['total']++;
            $files[$file]['levels'][$level] = ($files[$file]['levels'][$level] ?? 0) + 1;
            $files[$file]['codes'][$code] = ($files[$file]['codes'][$code] ?? 0) + 1;
            $total++;
        }
        ksort($files);
        $modes[$mode] = [
            'available' => true,
            'totalIssues' => $total,
            'files' => $files,
        ];
    }

    return [
        'available' => ($modes['project-configured']['available'] ?? false) || ($modes['raw-skip-ignores']['available'] ?? false),
        'analyzer' => 'mago',
        'modes' => $modes,
    ];
}

/** @return array<string,string> */
function composerDependencyRevisions(): array
{
    $lock = json_decode((string)file_get_contents(__DIR__ . '/../composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $versions = [];
    foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
        $name = $package['name'] ?? null;
        if (in_array($name, ['lekoala/kaly', 'symfony/filesystem', 'lekoala/kaly-db', 'lekoala/kaly-tests', 'carthage-software/mago'], true)) {
            $versions[$name] = (string)$package['version'];
        }
    }
    ksort($versions);

    return $versions;
}
