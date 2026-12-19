<?php

declare(strict_types=1);

use HeavyWorld\GuaranteePropagation\Pipelines\BoundaryAssertPipeline;
use HeavyWorld\GuaranteePropagation\Pipelines\BoundaryLocalPipeline;
use HeavyWorld\GuaranteePropagation\Pipelines\BoundaryManualPipeline;
use HeavyWorld\GuaranteePropagation\Pipelines\DefensivePipeline;
use HeavyWorld\GuaranteePropagation\Pipelines\DtoPipeline;
use HeavyWorld\GuaranteePropagation\Pipelines\PhpdocPipeline;
use HeavyWorld\GuaranteePropagation\Pipelines\SuppressedPipeline;
use HeavyWorld\GuaranteePropagation\Support\CanonicalReference;
use HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError;
use HeavyWorld\GuaranteePropagation\Support\Producers;
use HeavyWorld\GuaranteePropagation\Support\Tamper;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/guarantee-propagation-evolution.php';
foreach (glob(__DIR__ . '/../experiments/guarantee-propagation/src/Support/*.php') ?: [] as $file) {
    require_once $file;
}
foreach (glob(__DIR__ . '/../experiments/guarantee-propagation/src/Dto/*.php') ?: [] as $file) {
    require_once $file;
}
foreach (glob(__DIR__ . '/../experiments/guarantee-propagation/src/Pipelines/*.php') ?: [] as $file) {
    require_once $file;
}

$options = getopt('', ['out::', 'probe']);
$probe = array_key_exists('probe', $options);
$recordCount = $probe ? 20 : 100;
$iterations = $probe ? 120 : 1000;
$out = is_string($options['out'] ?? null) ? $options['out'] : __DIR__ . '/../benchmarks/results/guarantee-propagation.json';

$variants = [
    'phpdoc-shape' => [
        'class' => PhpdocPipeline::class,
        'establishment' => 'none at runtime',
        'representation' => 'mutable arrays plus precise producer-side PHPDoc shape',
        'postBoundaryProtection' => 'none',
    ],
    'documented-suppression' => [
        'class' => SuppressedPipeline::class,
        'establishment' => 'documented upstream assumption only',
        'representation' => 'mutable arrays plus analyzer expectations',
        'postBoundaryProtection' => 'none',
    ],
    'boundary-manual' => [
        'class' => BoundaryManualPipeline::class,
        'establishment' => 'manual validation once at entry boundary',
        'representation' => 'mutable arrays after boundary',
        'postBoundaryProtection' => 'none',
    ],
    'boundary-assert' => [
        'class' => BoundaryAssertPipeline::class,
        'establishment' => 'shared Assert validation once at entry boundary',
        'representation' => 'mutable arrays after boundary',
        'postBoundaryProtection' => 'none',
    ],
    'boundary-local-helpers' => [
        'class' => BoundaryLocalPipeline::class,
        'establishment' => 'local validation helpers once at entry boundary',
        'representation' => 'mutable arrays after boundary',
        'postBoundaryProtection' => 'none',
    ],
    'repeated-defensive' => [
        'class' => DefensivePipeline::class,
        'establishment' => 'manual validation repeated independently in each consumer pass',
        'representation' => 'mutable arrays throughout',
        'postBoundaryProtection' => 'consumer-local only',
    ],
    'validated-dto' => [
        'class' => DtoPipeline::class,
        'establishment' => 'validated readonly DTO construction once at entry boundary',
        'representation' => 'immutable typed objects after boundary',
        'postBoundaryProtection' => 'semantic mutation prevented by construction',
    ],
];

$validExternal = Producers::external($recordCount);
$validInternal = Producers::internal($recordCount);
$expected = CanonicalReference::expected($recordCount);
$expectedDigest = CanonicalReference::digest($expected);

$cases = [
    'valid-external' => [
        'producer' => 'untrusted-external',
        'injectionStage' => 'none',
        'input' => $validExternal,
        'afterBoundaryDefect' => null,
        'violationKind' => 'none',
    ],
    'valid-internal' => [
        'producer' => 'trusted-internal-established',
        'injectionStage' => 'none',
        'input' => $validInternal,
        'afterBoundaryDefect' => null,
        'violationKind' => 'none',
    ],
    'external-missing-quantity' => [
        'producer' => 'untrusted-external',
        'injectionStage' => 'external-input',
        'input' => Tamper::copyWithDefect($validExternal, 'missing-quantity'),
        'afterBoundaryDefect' => null,
        'violationKind' => 'contractual-shape',
    ],
    'external-negative-quantity' => [
        'producer' => 'untrusted-external',
        'injectionStage' => 'external-input',
        'input' => Tamper::copyWithDefect($validExternal, 'negative-quantity'),
        'afterBoundaryDefect' => null,
        'violationKind' => 'semantic-contractual',
    ],
    'external-numeric-string-quantity' => [
        'producer' => 'untrusted-external',
        'injectionStage' => 'external-input',
        'input' => Tamper::copyWithDefect($validExternal, 'numeric-string-quantity'),
        'afterBoundaryDefect' => null,
        'violationKind' => 'representation-contractual',
    ],
    'external-null-unit-price' => [
        'producer' => 'untrusted-external',
        'injectionStage' => 'external-input',
        'input' => Tamper::copyWithDefect($validExternal, 'null-unit-price'),
        'afterBoundaryDefect' => null,
        'violationKind' => 'contractual-shape',
    ],
    'internal-negative-quantity' => [
        'producer' => 'trusted-internal-established',
        'injectionStage' => 'internal-producer-output',
        'input' => Tamper::copyWithDefect($validInternal, 'negative-quantity'),
        'afterBoundaryDefect' => null,
        'violationKind' => 'semantic-contractual',
    ],
    'post-boundary-negative-quantity' => [
        'producer' => 'trusted-internal-established',
        'injectionStage' => 'after-validation-boundary',
        'input' => $validInternal,
        'afterBoundaryDefect' => 'negative-quantity',
        'violationKind' => 'semantic-contractual',
    ],
    'post-boundary-empty-sku' => [
        'producer' => 'trusted-internal-established',
        'injectionStage' => 'after-validation-boundary',
        'input' => $validInternal,
        'afterBoundaryDefect' => 'empty-sku',
        'violationKind' => 'semantic-contractual',
    ],
];

$propagationRows = [];
foreach ($cases as $caseName => $case) {
    foreach ($variants as $variantName => $variant) {
        $execution = executePipeline($variant['class'], $case['input'], $case['afterBoundaryDefect'], $case['producer']);
        $digest = CanonicalReference::digest($execution['result']);
        $propagationRows[] = [
            'case' => $caseName,
            'producer' => $case['producer'],
            'injectionStage' => $case['injectionStage'],
            'violationKind' => $case['violationKind'],
            'variant' => $variantName,
            'outcome' => $execution['outcome'],
            'detectionStage' => $execution['stage'],
            'detectionMechanism' => detectionMechanism($execution),
            'warnings' => $execution['warnings'],
            'warningMessages' => $execution['warningMessages'],
            'exception' => $execution['exception'],
            'canonicalDigestMatch' => $digest === null ? null : $digest === $expectedDigest,
            'propagatedSilently' => $execution['outcome'] === 'accepted' && $case['violationKind'] !== 'none',
            'semanticDigest' => $digest,
        ];
    }
}

$validRows = array_values(array_filter(
    $propagationRows,
    fn(array $row): bool => str_starts_with((string)$row['case'], 'valid-') && $row['canonicalDigestMatch'] === true,
));
$canonicalEquivalence = [
    'expectedDigest' => $expectedDigest,
    'validRows' => count($validRows),
    'allValidRowsCanonical' => count($validRows) === count($variants) * 2,
];

$variantRows = [];
foreach ($variants as $name => $variant) {
    $class = $variant['class'];
    $file = sourceFileForClass($class);
    $variantRows[$name] = $variant + [
        'sourceComplexity' => sourceMetrics($file),
        'narrowingCallsPerValidBatch' => method_exists($class, 'narrowingCalls') ? $class::narrowingCalls($recordCount) : 0,
        'artifactFile' => basename($file),
    ];
}

$staticAnalysis = magoAnalysisSummary(__DIR__ . '/../experiments/guarantee-propagation/src', ['Pipelines', 'Dto']);
$contractEvolution = contractEvolutionMatrix($variants, $probe ? 12 : 30, $staticAnalysis);

$artifact = [
    'schema' => 'heavy-world/guarantee-propagation@1',
    'generatedAt' => gmdate(DATE_ATOM),
    'environment' => [
        'php' => PHP_VERSION,
        'os' => PHP_OS_FAMILY . ' / ' . PHP_OS,
        'zendAssertions' => ini_get('zend.assertions'),
        'mago' => packageVersion('carthage-software/mago'),
    ],
    'dependencies' => composerDependencyRevisions(),
    'parameters' => [
        'recordCount' => $recordCount,
        'iterations' => $iterations,
        'probe' => $probe,
        'structuralCountersPrimary' => true,
        'timingsEnvironmentDependent' => true,
        'trustedProducerEstablishmentNarrowingCallsPerBatch' => 3 * $recordCount,
    ],
    'independentExpectedResult' => $expected,
    'canonicalEquivalence' => $canonicalEquivalence,
    'guaranteePropagation' => [
        'question' => 'What does it cost to establish a guarantee once, preserve it across consumers, and maintain it when the contract evolves?',
        'method' => 'same valid canonical output across implementations; injected defects at external input, trusted producer output and after the validation boundary',
        'trustModel' => [
            'external' => 'input is untrusted even when currently well shaped',
            'internal' => 'producer cheaply validates construction and documents a positive-int/non-empty-string output contract; the artifact separately tests what happens when that contract is breached after construction',
        ],
        'variants' => $variantRows,
        'cases' => array_map(fn(array $case): array => array_diff_key($case, ['input' => true]), $cases),
        'matrix' => $propagationRows,
        'staticAnalysis' => $staticAnalysis,
    ],
    'contractEvolution' => $contractEvolution,
    'diagnosticValue' => diagnosticValueAnalysis($propagationRows, $variantRows, $contractEvolution, $staticAnalysis),
    'secondaryRuntime' => [
        'validExternal' => measurePipelineBatch(variantClasses($variants), $validExternal, $iterations),
        'validInternalReuseOnly' => measureTrustedInternalBatch(variantClasses($variants), $validInternal, $iterations),
        'validInternalEndToEnd' => measureTrustedInternalEndToEnd(variantClasses($variants), count($validInternal), $iterations),
    ],
    'filesystemFollowup' => [
        'appendIntegrity' => appendIntegrityProbes($probe),
        'scope' => 'small follow-up only: concurrent fixed-size append records with and without cooperative locking; does not establish crash durability or cross-platform filesystem behavior',
    ],
];

$json = json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
$dir = dirname($out);
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
file_put_contents($out, $json);
echo $json;

/** @param class-string $class @param list<mixed> $records @return array<string,mixed> */
function executePipeline(string $class, array $records, ?string $afterBoundaryDefect, string $producer): array
{
    $warnings = [];
    set_error_handler(function (int $type, string $message) use (&$warnings): bool {
        if (($type & error_reporting()) !== 0) {
            $warnings[] = $message;
        }
        return true;
    });

    try {
        $trustedInternal = $producer === 'trusted-internal-established' && $class !== DefensivePipeline::class;
        if ($trustedInternal && $class === DtoPipeline::class) {
            $prepared = [];
            foreach ($records as $record) {
                if (!is_array($record)) {
                    throw new GuaranteeInputError('producer', 'Trusted DTO producer emitted a non-object record');
                }
                if (!is_string($record['sku'] ?? null) || !is_int($record['quantity'] ?? null) || !is_int($record['unitPrice'] ?? null)) {
                    throw new GuaranteeInputError('producer', 'Trusted DTO producer emitted a record outside its construction contract');
                }
                try {
                    $prepared[] = new HeavyWorld\GuaranteePropagation\Dto\OrderRecord(
                        $record['sku'],
                        $record['quantity'],
                        $record['unitPrice'],
                    );
                } catch (GuaranteeInputError $e) {
                    throw new GuaranteeInputError('producer', 'Trusted DTO producer could not establish its output contract', 0, $e);
                }
            }
        } elseif ($trustedInternal) {
            $prepared = $records;
        } else {
            $prepared = $class::prepare($records);
        }
        if ($afterBoundaryDefect !== null) {
            tamperPrepared($prepared, $afterBoundaryDefect);
        }
        $result = $class::consume($prepared);
        return [
            'outcome' => count($warnings) === 0 ? 'accepted' : 'accepted-with-warnings',
            'stage' => 'none',
            'warnings' => count($warnings),
            'warningMessages' => array_slice($warnings, 0, 3),
            'exception' => null,
            'result' => $result,
        ];
    } catch (GuaranteeInputError $e) {
        return [
            'outcome' => 'rejected-contract',
            'stage' => $e->stage,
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


/**
 * Mutates the representation exactly after the producer/boundary preparation
 * stage. Array representations remain mutable; readonly DTO mutation is a PHP
 * Error and is reported as a representation-level rejection.
 *
 * @param list<mixed> $prepared
 */
function tamperPrepared(array &$prepared, string $defect): void
{
    if (($prepared[0] ?? null) instanceof HeavyWorld\GuaranteePropagation\Dto\OrderRecord) {
        try {
            if ($defect === 'negative-quantity') {
                $prepared[0]->quantity = -1;
            } elseif ($defect === 'empty-sku') {
                $prepared[0]->sku = '';
            } else {
                throw new GuaranteeInputError('harness', "Unsupported post-boundary defect {$defect}");
            }
        } catch (Error $e) {
            throw new GuaranteeInputError('representation', 'The immutable representation prevents post-boundary semantic mutation', 0, $e);
        }

        throw new GuaranteeInputError('harness', 'Post-boundary mutation unexpectedly succeeded');
    }

    Tamper::applyInPlace($prepared, $defect);
}


/**
 * Manual diagnostic classification anchored to measured rows. The labels are
 * interpretation, while the referenced counts and defect outcomes are measured.
 *
 * @param list<array<string,mixed>> $propagationRows
 * @param array<string,array<string,mixed>> $variantRows
 * @param array<string,mixed> $contractEvolution
 * @param array<string,mixed> $staticAnalysis
 * @return array<string,mixed>
 */
function diagnosticValueAnalysis(array $propagationRows, array $variantRows, array $contractEvolution, array $staticAnalysis): array
{
    $rawIssueCount = static function (string $file) use ($staticAnalysis): ?int {
        return $staticAnalysis['modes']['raw-skip-ignores']['files'][$file]['total'] ?? null;
    };
    $silentlyAccepted = [];
    foreach ($propagationRows as $row) {
        if (($row['propagatedSilently'] ?? false) === true) {
            $key = $row['variant'] . '/' . $row['case'];
            $silentlyAccepted[$key] = ($silentlyAccepted[$key] ?? 0) + 1;
        }
    }

    $migrationDiagnosticCounts = [];
    foreach (($contractEvolution['matrix'] ?? []) as $row) {
        $key = $row['change'] . '/' . $row['variant'];
        $migrationDiagnosticCounts[$key] = $row['diagnostics']['introduced'] ?? 0;
    }

    return [
        'classificationMethod' => 'measured analyzer counts and injected-defect outcomes first; guarantee meanings are manually classified and are not inferred from warning counts alone',
        'representativeDiagnostics' => [
            'phpdoc-zero-diagnostic-confidence' => [
                'classification' => 'missing evidence of an established contract',
                'measuredFacts' => [
                    'rawConfiguredIssues' => 0,
                    'silentDefectRows' => count(array_filter($propagationRows, fn(array $row): bool => $row['variant'] === 'phpdoc-shape' && $row['propagatedSilently'] === true)),
                ],
                'interpretation' => 'A precise PHPDoc shape makes the consumption sites analyzable, but PHP does not enforce that shape at the untrusted boundary or after it. Zero diagnostics must not be read as demonstrated correctness.',
            ],
            'documented-suppression-compliance' => [
                'classification' => 'technically correct only inside a manually asserted upstream perimeter; no additional runtime guarantee',
                'measuredFacts' => [
                    'silentDefectRows' => count(array_filter($propagationRows, fn(array $row): bool => $row['variant'] === 'documented-suppression' && $row['propagatedSilently'] === true)),
                ],
                'interpretation' => 'Documented expectations remove the analyzer pressure without validating input. They are legitimate only when a producer-owned contract is independently established and its validity perimeter is explicit.',
            ],
            'boundary-mixed-assignment-warnings' => [
                'classification' => 'technically correct diagnostics that often require no additional consumer guarantee',
                'measuredFacts' => [
                    'boundaryManualRawWarnings' => $rawIssueCount('BoundaryManualPipeline.php'),
                    'boundaryAssertRawWarnings' => $rawIssueCount('BoundaryAssertPipeline.php'),
                    'boundaryLocalRawWarnings' => $rawIssueCount('BoundaryLocalPipeline.php'),
                    'dtoRawWarnings' => $rawIssueCount('DtoPipeline.php'),
                    'boundaryRejectionRows' => count(array_filter($propagationRows, fn(array $row): bool => str_starts_with((string)$row['variant'], 'boundary-') && $row['outcome'] === 'rejected-contract')),
                ],
                'interpretation' => 'The values are genuinely mixed before narrowing, but the boundary already performs the needed validation. Treating each use site as an independent problem would duplicate narrowing rather than establish a better contract.',
            ],
            'defensive-consumer-mixed-warnings' => [
                'classification' => 'plausible risk confirmed by the post-boundary injection matrix',
                'measuredFacts' => [
                    'rawWarnings' => $rawIssueCount('DefensivePipeline.php'),
                    'narrowingCallsPerValidBatch' => $variantRows['repeated-defensive']['narrowingCallsPerValidBatch'] ?? null,
                    'postBoundaryRejections' => count(array_filter($propagationRows, fn(array $row): bool => $row['variant'] === 'repeated-defensive' && str_starts_with((string)$row['case'], 'post-boundary-') && $row['outcome'] === 'rejected-contract')),
                ],
                'interpretation' => 'Here the diagnostics correspond to a real missing upstream guarantee. The local fix works, but it repeats the same establishment cost in every consumer instead of preserving a guarantee established once.',
            ],
            'phpdoc-migration-redundant-checks' => [
                'classification' => 'technically correct if the documented shape is true; missing evidence when the shape is only assumed',
                'measuredFacts' => [
                    'optionalUnitPriceIssues' => $migrationDiagnosticCounts['optional-unit-price/phpdoc-shape'] ?? null,
                    'decimalUnitPriceIssues' => $migrationDiagnosticCounts['decimal-unit-price/phpdoc-shape'] ?? null,
                    'strictSkuIssues' => $migrationDiagnosticCounts['strict-sku-format/phpdoc-shape'] ?? null,
                ],
                'interpretation' => 'When migration adds runtime enforcement to the PHPDoc variant, Mago correctly calls some checks redundant relative to the docblock. That does not mean the checks are unnecessary for untrusted input; it means the documented contract and actual trust boundary disagree.',
            ],
        ],
        'remediationByGuaranteeAdded' => [
            'suppress-or-document-expectation' => [
                'warningsRemoved' => 'can reach zero in the measured scan',
                'guaranteeAdded' => 'none by itself',
                'validUse' => 'record ownership of an independently established upstream contract',
            ],
            'local-consumer-narrowing' => [
                'warningsRemoved' => 'removes local mixed-type evidence',
                'guaranteeAdded' => 'consumer-local only; no producer or batch-wide propagation',
                'measuredCost' => '12 narrowing calls per record across four consumer passes in the repeated-defensive implementation',
            ],
            'boundary-validation-once' => [
                'warningsRemoved' => 'allows consumer contracts to remain precise',
                'guaranteeAdded' => 'establishes field/type/invariant contract for subsequently prepared data',
                'measuredLimit' => 'mutable arrays did not preserve that guarantee after the post-boundary tamper point',
            ],
            'validated-immutable-dto' => [
                'warningsRemoved' => 'allows consumer contracts to remain precise',
                'guaranteeAdded' => 'boundary establishment plus prevention of the tested post-construction semantic mutation',
                'measuredLimit' => 'higher representation and construction complexity; batch-level uniqueness still required a separate consumer/pipeline rule',
            ],
        ],
        'analyzerPlacementInvestigation' => [
            'result' => 'inconclusive as a claim about developer behavior; structurally, mixed-type diagnostics are anchored at consumption expressions, so a warning-count-driven remediation naturally invites local narrowing even when the missing guarantee belongs to the producer or boundary',
            'evidence' => 'The repeated-defensive migration needed four source locations for the stricter sku invariant while boundary implementations needed one; this is measured source ripple, not a direct observation of developer choices.',
        ],
        'silentAcceptanceKeys' => array_keys($silentlyAccepted),
    ];
}

/** @param array<string,array<string,mixed>> $variants @return array<string,class-string> */
function variantClasses(array $variants): array
{
    $classes = [];
    foreach ($variants as $name => $variant) {
        $classes[$name] = $variant['class'];
    }

    return $classes;
}

/** @param array<string,mixed> $execution */
function detectionMechanism(array $execution): string
{
    if ($execution['outcome'] === 'rejected-contract') {
        return 'explicit-domain-contract';
    }
    if ($execution['outcome'] === 'php-incidental-error') {
        return $execution['warnings'] > 0 ? 'php-warning-or-error' : 'php-type-error';
    }
    if ($execution['outcome'] === 'accepted-with-warnings') {
        return 'php-warning-only';
    }

    return 'none';
}



/**
 * Measures producer establishment plus downstream consumption for the trusted
 * internal path. Unlike validInternalReuseOnly, this includes the cost of
 * establishing the producer contract once.
 *
 * @param array<string,class-string> $classes
 * @return array<string,array<string,mixed>>
 */
function measureTrustedInternalEndToEnd(array $classes, int $recordCount, int $iterations): array
{
    $makeInput = function (string $class) use ($recordCount): array {
        return $class === DtoPipeline::class ? Producers::internalDtos($recordCount) : Producers::internal($recordCount);
    };

    $digests = [];
    foreach ($classes as $name => $class) {
        $digests[$name] = CanonicalReference::digest($class::consume($makeInput($class)));
    }

    $samples = [];
    for ($round = 0; $round < 5; $round++) {
        $elapsedNs = array_fill_keys(array_keys($classes), 0);
        for ($i = 0; $i < $iterations; $i++) {
            $ordered = $i % 2 === 1 ? array_reverse($classes, true) : $classes;
            foreach ($ordered as $name => $class) {
                $start = hrtime(true);
                $input = $makeInput($class);
                $class::consume($input);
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
        $rows[$name] = [
            'iterations' => $iterations,
            'rounds' => 5,
            'microsecondsPerBatch' => round($samples[$name][2], 3),
            'sampleMicrosecondsPerBatch' => array_map(fn(float $value): float => round($value, 3), $samples[$name]),
            'ordering' => 'trusted internal establishment plus consumption; round-robin alternating forward/reverse order; median of five rounds',
            'canonicalDigest' => $digests[$name],
        ];
    }

    return $rows;
}

/**
 * Measures consumption of the explicitly established internal contract. Array
 * implementations reuse the producer guarantee directly; the defensive style
 * intentionally distrusts it and pays repeated narrowing; the DTO producer
 * constructs validated objects as its own representation-specific contract.
 *
 * @param array<string,class-string> $classes
 * @param list<mixed> $records
 * @return array<string,array<string,mixed>>
 */
function measureTrustedInternalBatch(array $classes, array $records, int $iterations): array
{
    $preparedInputs = [];
    $digests = [];
    foreach ($classes as $name => $class) {
        if ($class === DtoPipeline::class) {
            $preparedInputs[$name] = Producers::internalDtos(count($records));
        } else {
            $preparedInputs[$name] = $records;
        }
        $digests[$name] = CanonicalReference::digest($class::consume($preparedInputs[$name]));
    }

    $samples = [];
    for ($round = 0; $round < 5; $round++) {
        $elapsedNs = array_fill_keys(array_keys($classes), 0);
        for ($i = 0; $i < $iterations; $i++) {
            $ordered = $i % 2 === 1 ? array_reverse($classes, true) : $classes;
            foreach ($ordered as $name => $class) {
                $start = hrtime(true);
                $class::consume($preparedInputs[$name]);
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
        $rows[$name] = [
            'iterations' => $iterations,
            'rounds' => 5,
            'microsecondsPerBatch' => round($samples[$name][2], 3),
            'sampleMicrosecondsPerBatch' => array_map(fn(float $value): float => round($value, 3), $samples[$name]),
            'ordering' => 'trusted internal producer path; round-robin alternating forward/reverse order; median of five rounds',
            'canonicalDigest' => $digests[$name],
        ];
    }

    return $rows;
}

/** @param array<string,class-string> $classes @param list<mixed> $records @return array<string,array<string,mixed>> */
function measurePipelineBatch(array $classes, array $records, int $iterations): array
{
    $digests = [];
    foreach ($classes as $name => $class) {
        $digests[$name] = CanonicalReference::digest($class::process($records));
    }

    $samples = [];
    for ($round = 0; $round < 5; $round++) {
        $elapsedNs = array_fill_keys(array_keys($classes), 0);
        for ($i = 0; $i < $iterations; $i++) {
            $ordered = $i % 2 === 1 ? array_reverse($classes, true) : $classes;
            foreach ($ordered as $name => $class) {
                $start = hrtime(true);
                $class::process($records);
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
        $rows[$name] = [
            'iterations' => $iterations,
            'rounds' => 5,
            'microsecondsPerBatch' => round($samples[$name][2], 3),
            'sampleMicrosecondsPerBatch' => array_map(fn(float $value): float => round($value, 3), $samples[$name]),
            'ordering' => 'round-robin one batch per variant per iteration, alternating forward/reverse order; median of five rounds',
            'canonicalDigest' => $digests[$name],
        ];
    }

    return $rows;
}

/** @return array<string,array<string,mixed>> */
function appendIntegrityProbes(bool $probe): array
{
    if (!extension_loaded('pcntl')) {
        return ['unlocked' => ['skipped' => 'pcntl unavailable'], 'cooperative-lock' => ['skipped' => 'pcntl unavailable']];
    }

    $workers = 4;
    $recordsPerWorker = $probe ? 40 : 120;
    return [
        'unlocked' => appendIntegrityProbe(false, $workers, $recordsPerWorker),
        'cooperative-lock' => appendIntegrityProbe(true, $workers, $recordsPerWorker),
        'workers' => $workers,
        'recordsPerWorker' => $recordsPerWorker,
        'recordBytes' => 128,
        'interpretationScope' => 'Linux regular-file append probe with small fixed records; absence of corruption is observed behavior in this workload, not a portability or durability theorem',
    ];
}

/** @return array<string,mixed> */
function appendIntegrityProbe(bool $locked, int $workers, int $recordsPerWorker): array
{
    $dir = sys_get_temp_dir() . '/gp-append-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $path = $dir . '/records.log';
    $ready = $dir . '/ready';
    file_put_contents($path, '');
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
            for ($sequence = 0; $sequence < $recordsPerWorker; $sequence++) {
                appendFixedRecord($path, $worker, $sequence, $locked);
            }
            exit(0);
        }
        $pids[] = $pid;
    }

    file_put_contents($ready, 'go');
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $bytes = (string)file_get_contents($path);
    $recordBytes = 128;
    $completeRecords = intdiv(strlen($bytes), $recordBytes);
    $malformed = strlen($bytes) % $recordBytes !== 0 ? 1 : 0;
    $seen = [];
    $invalidRecords = 0;
    for ($offset = 0; $offset < $completeRecords; $offset++) {
        $record = substr($bytes, $offset * $recordBytes, $recordBytes);
        if (!preg_match('/^GP1 worker=(\d+) sequence=(\d+) checksum=([0-9a-f]{8}) /', $record, $matches)) {
            $invalidRecords++;
            continue;
        }
        $worker = (int)$matches[1];
        $sequence = (int)$matches[2];
        $payload = 'worker=' . $worker . ' sequence=' . $sequence;
        if ($matches[3] !== substr(hash('sha256', $payload), 0, 8)) {
            $invalidRecords++;
            continue;
        }
        $seen[$worker][$sequence] = true;
    }

    $missing = 0;
    for ($worker = 0; $worker < $workers; $worker++) {
        for ($sequence = 0; $sequence < $recordsPerWorker; $sequence++) {
            if (!isset($seen[$worker][$sequence])) {
                $missing++;
            }
        }
    }
    cleanupTree($dir);

    return [
        'mode' => $locked ? 'cooperative-lock' : 'unlocked',
        'expectedBytes' => $workers * $recordsPerWorker * $recordBytes,
        'actualBytes' => strlen($bytes),
        'completeRecords' => $completeRecords,
        'invalidRecords' => $invalidRecords,
        'malformedTailBytes' => $malformed === 1 ? strlen($bytes) % $recordBytes : 0,
        'missingLogicalRecords' => $missing,
        'recordIntegrityHeld' => $invalidRecords === 0 && $missing === 0 && strlen($bytes) === $workers * $recordsPerWorker * $recordBytes,
    ];
}

function appendFixedRecord(string $path, int $worker, int $sequence, bool $locked): void
{
    $payload = 'worker=' . $worker . ' sequence=' . $sequence;
    $record = sprintf('GP1 %s checksum=%s ', $payload, substr(hash('sha256', $payload), 0, 8));
    $record = str_pad($record, 127, 'x') . "\n";
    if (strlen($record) !== 128) {
        throw new RuntimeException('Invalid probe record length');
    }

    $flags = FILE_APPEND | ($locked ? LOCK_EX : 0);
    $result = file_put_contents($path, $record, $flags);
    if ($result !== 128) {
        throw new RuntimeException('Append record write failed or was incomplete');
    }
    usleep(20);
}

function cleanupTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $base) {
        if ($base === '.' || $base === '..') {
            continue;
        }
        $child = $path . '/' . $base;
        if (is_dir($child) && !is_link($child)) {
            cleanupTree($child);
        } else {
            unlink($child);
        }
    }
    rmdir($path);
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

/** @return array{lines:int,nonEmptyLines:int,methods:int,branchLikeTokens:int,callLikeTokens:int} */
function sourceMetrics(string $file): array
{
    $source = (string)file_get_contents($file);
    $tokens = token_get_all($source);
    $methods = 0;
    $branches = 0;
    $calls = 0;
    foreach ($tokens as $index => $token) {
        if (!is_array($token)) {
            if ($token === '(') {
                $calls++;
            }
            continue;
        }
        if ($token[0] === T_FUNCTION) {
            $methods++;
        }
        if (in_array($token[0], [T_IF, T_FOREACH, T_FOR, T_WHILE, T_CATCH, T_BOOLEAN_AND, T_BOOLEAN_OR, T_COALESCE], true)) {
            $branches++;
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

/** @param list<string> $subdirectories @return array<string,mixed> */
function magoAnalysisSummary(string $path, array $subdirectories): array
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
        $decoded = is_string($output) ? json_decode($output, true) : null;
        if (!is_array($decoded) || !isset($decoded['issues']) || !is_array($decoded['issues'])) {
            $modes[$mode] = ['available' => false];
            continue;
        }

        $files = [];
        $total = 0;
        foreach ($decoded['issues'] as $issue) {
            $annotations = $issue['annotations'] ?? [];
            if (!is_array($annotations) || !isset($annotations[0]['span']['file_id']['path'])) {
                continue;
            }
            $fullPath = (string)$annotations[0]['span']['file_id']['path'];
            $included = false;
            foreach ($subdirectories as $subdirectory) {
                if (str_contains($fullPath, '/' . $subdirectory . '/')) {
                    $included = true;
                    break;
                }
            }
            if (!$included) {
                continue;
            }
            $file = basename($fullPath);
            $level = strtolower((string)($issue['level'] ?? 'unknown'));
            $code = (string)($issue['code'] ?? 'unknown');
            $line = $issue['annotations'][0]['span']['start']['line'] ?? null;
            $files[$file] ??= ['total' => 0, 'levels' => [], 'codes' => [], 'issues' => []];
            $files[$file]['total']++;
            $files[$file]['levels'][$level] = ($files[$file]['levels'][$level] ?? 0) + 1;
            $files[$file]['codes'][$code] = ($files[$file]['codes'][$code] ?? 0) + 1;
            $files[$file]['issues'][] = [
                'code' => $code,
                'fileBasename' => $file,
                'normalizedLine' => is_int($line) ? normalizedDiagnosticSourceLine($fullPath, $line) : null,
            ];
            $total++;
        }
        ksort($files);
        $modes[$mode] = ['available' => true, 'totalIssues' => $total, 'files' => $files];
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
        if (in_array($name, ['lekoala/kaly', 'symfony/filesystem', 'carthage-software/mago'], true)) {
            $versions[$name] = (string)$package['version'];
        }
    }
    ksort($versions);
    return $versions;
}

function packageVersion(string $name): ?string
{
    return composerDependencyRevisions()[$name] ?? null;
}
