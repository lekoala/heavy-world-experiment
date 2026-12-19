<?php

declare(strict_types=1);

use HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError;
use HeavyWorld\GuaranteePropagation\Support\CanonicalReference;
use HeavyWorld\GuaranteePropagation\Support\Producers;

/**
 * Builds executable migration copies. The transformations are intentionally
 * textual and fail loudly when an anchor disappears: the copies are evidence
 * about remediation footprint, not a reusable migration framework.
 *
 * @param array<string,array<string,mixed>> $variants
 * @param array<string,mixed> $baselineStaticAnalysis
 * @return array<string,mixed>
 */
function contractEvolutionMatrix(array $variants, int $recordCount, array $baselineStaticAnalysis): array
{
    $changes = contractChangeDefinitions();
    $root = dirname(__DIR__) . '/benchmarks/tmp/guarantee-propagation-evolution';
    cleanupTree($root);
    mkdir($root, 0777, true);

    $rows = [];
    $written = [];
    foreach ($changes as $changeName => $change) {
        foreach ($variants as $variantName => $variant) {
            $combo = $changeName . '/' . $variantName;
            $sources = migrationSources($variantName, $variant['class']);
            $baselineSources = $sources;
            try {
                $sources = transformMigrationSources($variantName, $changeName, $sources);
                $transformError = null;
            } catch (Throwable $e) {
                $transformError = $e->getMessage();
            }

            $dir = $root . '/' . $changeName . '/' . $variantName;
            mkdir($dir, 0777, true);
            $namespace = 'HeavyWorld\\GuaranteePropagation\\Evolved\\' . ucfirst(str_replace('-', '', $changeName));
            $files = [];
            foreach ($sources as $file => $source) {
                $target = $dir . '/' . basename($file);
                $source = rewriteMigrationNamespace($source, $namespace);
                file_put_contents($target, $source);
                $files[basename($file)] = $target;
                $written[] = $target;
            }

            foreach ($files as $file) {
                require_once $file;
            }

            $footprint = [
                'productionFilesModified' => 0,
                'sourceLocationsModified' => 0,
                'addedLines' => 0,
                'removedLines' => 0,
                'perFile' => [],
            ];
            foreach ($sources as $file => $source) {
                $diff = unifiedDiffMetrics($baselineSources[$file], $source);
                if ($diff['sourceLocationsModified'] > 0) {
                    $footprint['productionFilesModified']++;
                }
                $footprint['sourceLocationsModified'] += $diff['sourceLocationsModified'];
                $footprint['addedLines'] += $diff['addedLines'];
                $footprint['removedLines'] += $diff['removedLines'];
                $footprint['perFile'][basename($file)] = $diff;
            }
            $footprint['validationOrNarrowingLocationsModified'] = array_sum(array_column($footprint['perFile'], 'validationOrNarrowingLocationsModified'));
            $footprint['phpdocContractLocationsModified'] = array_sum(array_column($footprint['perFile'], 'phpdocContractLocationsModified'));
            $footprint['analyzerExpectationLocationsModified'] = array_sum(array_column($footprint['perFile'], 'analyzerExpectationLocationsModified'));
            $footprint['testImpact'] = [
                'persistentTestFilesModified' => 0,
                'behavioralProbesAdded' => 2,
                'interpretation' => 'the migration harness adds one valid-output probe and one invalid-contract probe per corrected copy; persistent application-test migration is intentionally outside this small laboratory copy',
            ];

            $validInput = evolvedInput($changeName, $recordCount, false);
            $invalidInput = evolvedInput($changeName, $recordCount, true);
            $expected = expectedForNormalizedRecords(normalizedEvolvedRecords($changeName, $recordCount));
            $expectedDigest = CanonicalReference::digest($expected);

            $originalClass = $variant['class'];
            $incompleteValid = executeSimpleProcess($originalClass, $validInput);
            $incompleteInvalid = executeSimpleProcess($originalClass, $invalidInput);

            $evolvedClass = $namespace . '\\' . shortClassName($originalClass);
            $evolvedValid = $transformError === null && class_exists($evolvedClass)
                ? executeSimpleProcess($evolvedClass, $validInput)
                : ['outcome' => 'migration-transform-failed', 'warnings' => 0, 'exception' => $transformError, 'result' => null];
            $evolvedInvalid = $transformError === null && class_exists($evolvedClass)
                ? executeSimpleProcess($evolvedClass, $invalidInput)
                : ['outcome' => 'migration-transform-failed', 'warnings' => 0, 'exception' => $transformError, 'result' => null];

            $baselineIssues = 0;
            foreach (array_keys($sources) as $sourceFile) {
                $baselineIssues += $baselineStaticAnalysis['modes']['raw-skip-ignores']['files'][basename($sourceFile)]['total'] ?? 0;
            }

            $rows[] = [
                'change' => $changeName,
                'variant' => $variantName,
                'semantics' => $change['semantics'],
                'necessaryBusinessChange' => $change['necessaryBusinessChange'],
                'transformError' => $transformError,
                'footprint' => $footprint,
                'migrationDirectory' => str_replace(dirname(__DIR__) . '/', '', $dir),
                'sourceFiles' => array_map('basename', array_keys($sources)),
                'incompleteMigration' => [
                    'validEvolvedInput' => migrationRuntimeOutcome($incompleteValid, $expectedDigest),
                    'invalidEvolvedInput' => migrationRuntimeOutcome($incompleteInvalid, $expectedDigest),
                ],
                'correctedMigration' => [
                    'validEvolvedInput' => migrationRuntimeOutcome($evolvedValid, $expectedDigest),
                    'invalidEvolvedInput' => migrationRuntimeOutcome($evolvedInvalid, $expectedDigest),
                ],
                'baselineRawIssues' => $baselineIssues,
            ];
        }
    }

    $analysis = migrationStaticAnalysis($root);
    foreach ($rows as &$row) {
        $prefix = $row['migrationDirectory'] . '/';
        $issues = 0;
        $codes = [];
        foreach ($analysis['files'] as $file => $detail) {
            if (!str_starts_with($file, $prefix)) {
                continue;
            }
            $issues += $detail['total'];
            foreach ($detail['codes'] as $code => $count) {
                $codes[$code] = ($codes[$code] ?? 0) + $count;
            }
        }
        $baselineIssues = $row['baselineRawIssues'];
        $migrationFiles = [];
        foreach ($analysis['files'] as $file => $detail) {
            if (str_starts_with($file, $prefix)) {
                $migrationFiles[$file] = $detail;
            }
        }
        $baselineFiles = [];
        foreach ($row['sourceFiles'] as $sourceFile) {
            $basename = basename($sourceFile);
            if (isset($baselineStaticAnalysis['modes']['raw-skip-ignores']['files'][$basename])) {
                $baselineFiles[$basename] = $baselineStaticAnalysis['modes']['raw-skip-ignores']['files'][$basename];
            }
        }
        $diagnosticDelta = diagnosticMultisetDelta($baselineFiles, $migrationFiles);
        unset($row['baselineRawIssues'], $row['sourceFiles']);
        $row['staticAnalysis'] = [
            'correctedMigrationIssues' => $issues,
            'codes' => $codes,
        ];
        $row['diagnostics'] = [
            'baselineRawIssues' => $baselineIssues,
            'correctedMigrationIssues' => $issues,
            'introduced' => $diagnosticDelta['introduced'],
            'resolved' => $diagnosticDelta['resolved'],
            'introducedIdentities' => $diagnosticDelta['introducedIdentities'],
            'resolvedIdentities' => $diagnosticDelta['resolvedIdentities'],
            'netIncrease' => max(0, $issues - $baselineIssues),
            'netDecrease' => max(0, $baselineIssues - $issues),
            'comparisonMode' => 'raw Mago scan with ignores skipped; introduced/resolved compare diagnostic multisets by rule, file basename and normalized source line so line movement alone is not a new diagnostic; replacing the diagnostic-bearing source line counts as one resolved and one introduced diagnostic; active mago-expect annotations remain part of the implementation contract',
        ];
    }
    unset($row);

    cleanupTree($root);

    return [
        'method' => 'independent textual migration copies loaded under isolated namespaces; valid evolved output checked against an independent expected result; incomplete migration means the original implementation is executed unchanged against the evolved contract inputs',
        'changes' => $changes,
        'matrix' => $rows,
        'interpretationLimits' => [
            'Footprint counts are measured on focused migration copies, not on a large application.',
            'The transformations choose one plausible minimal remediation per implementation; alternative placements are classified in the diagnostic analysis rather than hidden.',
            'Static analyzer counts compare migration copies in isolation and are not a global project-quality score.',
            'Validation, PHPDoc and analyzer-expectation locations are lexical classifications of changed diff hunks; behavioral probe counts are harness evidence rather than persistent application-test migration.',
        ],
    ];
}

/** @return array<string,array<string,string>> */
function contractChangeDefinitions(): array
{
    return [
        'optional-unit-price' => [
            'semantics' => 'unitPrice may be null; null is normalized once to zero minor units, while other input rules stay unchanged',
            'necessaryBusinessChange' => 'define the meaning of a missing price and carry the zero-price result',
        ],
        'decimal-unit-price' => [
            'semantics' => 'external unitPrice is a decimal major-unit string with exactly two fraction digits; the internal contract remains integer minor units',
            'necessaryBusinessChange' => 'convert the external representation exactly once or in every consumer that still owns narrowing',
        ],
        'strict-sku-format' => [
            'semantics' => 'sku must match sku- followed by exactly four digits',
            'necessaryBusinessChange' => 'enforce the stricter business invariant and reject nonconforming identifiers',
        ],
        'unique-sku-consumer' => [
            'semantics' => 'the label consumer additionally requires sku uniqueness across the batch',
            'necessaryBusinessChange' => 'establish batch-level uniqueness where the stronger consumer guarantee is owned',
        ],
    ];
}

/** @return list<array<string,mixed>> */
function evolvedInput(string $change, int $count, bool $invalid): array
{
    $records = Producers::seedRecords($count);
    if ($change === 'optional-unit-price') {
        $records[0]['unitPrice'] = $invalid ? 'not-a-price' : null;
        return $records;
    }
    if ($change === 'decimal-unit-price') {
        foreach ($records as &$record) {
            $record['unitPrice'] = sprintf('%.2f', $record['unitPrice'] / 100);
        }
        unset($record);
        if ($invalid) {
            $records[0]['unitPrice'] = 'not-a-price';
        }
        return $records;
    }
    if ($change === 'strict-sku-format') {
        if ($invalid) {
            $records[0]['sku'] = 'bad';
        }
        return $records;
    }
    if ($change === 'unique-sku-consumer') {
        if ($invalid) {
            $records[0]['sku'] = $records[1]['sku'];
        }
        return $records;
    }

    throw new RuntimeException("Unknown contract change {$change}");
}

/** @return list<array{sku:string,quantity:int,unitPrice:int}> */
function normalizedEvolvedRecords(string $change, int $count): array
{
    $records = Producers::seedRecords($count);
    if ($change === 'optional-unit-price') {
        $records[0]['unitPrice'] = 0;
    }

    return $records;
}

/** @param list<array{sku:string,quantity:int,unitPrice:int}> $records @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>} */
function expectedForNormalizedRecords(array $records): array
{
    $totalMinor = 0;
    $quantityTotal = 0;
    $premiumCount = 0;
    $labels = [];
    foreach ($records as $record) {
        $totalMinor += $record['quantity'] * $record['unitPrice'];
        $quantityTotal += $record['quantity'];
        if ($record['quantity'] >= 3) {
            $premiumCount++;
        }
        $labels[] = $record['sku'] . ':' . $record['quantity'];
    }

    return [
        'count' => count($records),
        'totalMinor' => $totalMinor,
        'quantityTotal' => $quantityTotal,
        'premiumCount' => $premiumCount,
        'labels' => $labels,
    ];
}

/** @param class-string $class @return array<string,string> */
function migrationSources(string $variant, string $class): array
{
    $files = [sourceFileForClass($class)];
    if ($variant === 'validated-dto') {
        $files[] = dirname(__DIR__) . '/experiments/guarantee-propagation/src/Dto/OrderRecord.php';
    }

    $sources = [];
    foreach ($files as $file) {
        $sources[$file] = (string)file_get_contents($file);
    }

    return $sources;
}

/** @param array<string,string> $sources @return array<string,string> */
function transformMigrationSources(string $variant, string $change, array $sources): array
{
    foreach ($sources as $file => $source) {
        if (str_ends_with($file, 'OrderRecord.php')) {
            $sources[$file] = transformOrderRecordMigration($change, $source);
            continue;
        }

        $sources[$file] = match (true) {
            in_array($variant, ['phpdoc-shape', 'documented-suppression'], true) => transformPassPipelineMigration($variant, $change, $source),
            $variant === 'boundary-manual' => transformManualBoundaryMigration($change, $source),
            $variant === 'boundary-assert' => transformAssertBoundaryMigration($change, $source),
            $variant === 'boundary-local-helpers' => transformLocalBoundaryMigration($change, $source),
            $variant === 'repeated-defensive' => transformDefensiveMigration($change, $source),
            $variant === 'validated-dto' => transformDtoPipelineMigration($change, $source),
            default => throw new RuntimeException("No migration transform for {$variant}"),
        };
    }

    return $sources;
}


function updatePhpdocMigrationContract(string $change, string $source): string
{
    $prepareParam = '     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}> $records' . "\n" . '     * @return list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}>';
    if ($change === 'optional-unit-price') {
        $source = replaceOnceText(
            $source,
            $prepareParam,
            '     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int|null}> $records' . "\n" . '     * @return list<array{sku:non-empty-string,quantity:positive-int,unitPrice:non-negative-int}>',
        );
        $consumerParam = '     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}> $records' . "\n" . '     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}';
        $source = replaceOnceText(
            $source,
            $consumerParam,
            '     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:non-negative-int}> $records' . "\n" . '     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}',
        );
        return replaceOnceText(
            $source,
            $consumerParam,
            '     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int|null}> $records' . "\n" . '     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}',
        );
    }

    if ($change === 'decimal-unit-price') {
        $source = str_replace(
            '     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}> $records' . "\n" . '     * @return list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}>',
            '     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:non-empty-string}> $records' . "\n" . '     * @return list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}>',
            $source,
        );
        $consumerParam = '     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:positive-int}> $records' . "\n" . '     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}';
        $processPos = strpos($source, '    public static function process');
        if ($processPos === false) {
            throw new RuntimeException('PHPDoc migration process method anchor missing');
        }
        $beforeProcess = substr($source, 0, $processPos);
        $docPos = strrpos($beforeProcess, $consumerParam);
        if ($docPos === false) {
            throw new RuntimeException('PHPDoc migration process contract anchor missing');
        }
        $source = substr($source, 0, $docPos)
            . '     * @param list<array{sku:non-empty-string,quantity:positive-int,unitPrice:non-empty-string}> $records' . "\n" . '     * @return array{count:int,totalMinor:int,quantityTotal:int,premiumCount:int,labels:list<string>}'
            . substr($source, $docPos + strlen($consumerParam));
    }

    return $source;
}

function transformPassPipelineMigration(string $variant, string $change, string $source): string
{
    if ($variant === 'phpdoc-shape') {
        $source = updatePhpdocMigrationContract($change, $source);
    }
    $identity = "    public static function prepare(array \$records): array\n    {\n        return \$records;\n    }";
    if ($change === 'optional-unit-price') {
        $body = "    public static function prepare(array \$records): array\n    {\n        \$normalized = [];\n        foreach (\$records as \$index => \$record) {\n            if (!is_array(\$record)) {\n                throw new \\HeavyWorld\\GuaranteePropagation\\Support\\GuaranteeInputError('boundary', \"Record {\$index} is not an object\");\n            }\n            if ((\$record['unitPrice'] ?? null) === null) {\n                \$record['unitPrice'] = 0;\n            }\n            if (!is_int(\$record['unitPrice']) || \$record['unitPrice'] < 0) {\n                throw new \\HeavyWorld\\GuaranteePropagation\\Support\\GuaranteeInputError('boundary', \"Record {\$index} has no non-negative integer unitPrice\");\n            }\n            \$normalized[] = \$record;\n        }\n\n        return \$normalized;\n    }";
        $source = replaceOnceText($source, $identity, $body);
    } elseif ($change === 'decimal-unit-price') {
        $body = "    public static function prepare(array \$records): array\n    {\n        \$normalized = [];\n        foreach (\$records as \$index => \$record) {\n            if (!is_array(\$record)) {\n                throw new \\HeavyWorld\\GuaranteePropagation\\Support\\GuaranteeInputError('boundary', \"Record {\$index} is not an object\");\n            }\n            \$record['unitPrice'] = self::decimalStringToMinorUnits(\$record['unitPrice'] ?? null, \$index);\n            \$normalized[] = \$record;\n        }\n\n        return \$normalized;\n    }";
        $source = replaceOnceText($source, $identity, $body);
        $source = appendMigrationHelper($source, decimalHelperSource());
    } elseif ($change === 'strict-sku-format') {
        $body = "    public static function prepare(array \$records): array\n    {\n        foreach (\$records as \$index => \$record) {\n            if (!is_array(\$record) || !is_string(\$record['sku'] ?? null) || preg_match('/^sku-\\d{4}\$/', \$record['sku']) !== 1) {\n                throw new \\HeavyWorld\\GuaranteePropagation\\Support\\GuaranteeInputError('boundary', \"Record {\$index} violates the sku format\");\n            }\n        }\n\n        return \$records;\n    }";
        $source = replaceOnceText($source, $identity, $body);
    } elseif ($change === 'unique-sku-consumer') {
        $source = addArraySkuUniqueness($source);
    }

    return $source;
}

function transformManualBoundaryMigration(string $change, string $source): string
{
    if ($change === 'optional-unit-price') {
        $source = str_replace('unitPrice:positive-int', 'unitPrice:non-negative-int', $source);
        $source = replaceOnceText(
            $source,
            "        if (!is_int(\$unitPrice) || \$unitPrice < 1) {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has no positive integer unitPrice\");\n        }",
            "        if (\$unitPrice === null) {\n            \$unitPrice = 0;\n        }\n        if (!is_int(\$unitPrice) || \$unitPrice < 0) {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has no non-negative integer unitPrice\");\n        }",
        );
    } elseif ($change === 'decimal-unit-price') {
        $source = replaceOnceText(
            $source,
            "        if (!is_int(\$unitPrice) || \$unitPrice < 1) {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has no positive integer unitPrice\");\n        }",
            "        \$unitPrice = self::decimalStringToMinorUnits(\$unitPrice, \$index);",
        );
        $source = appendMigrationHelper($source, decimalHelperSource());
    } elseif ($change === 'strict-sku-format') {
        $source = replaceOnceText(
            $source,
            "        if (!is_string(\$sku) || \$sku === '') {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has no non-empty string sku\");\n        }",
            "        if (!is_string(\$sku) || \$sku === '') {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has no non-empty string sku\");\n        }\n        if (preg_match('/^sku-\\d{4}\$/', \$sku) !== 1) {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} violates the sku format\");\n        }",
        );
    } elseif ($change === 'unique-sku-consumer') {
        $source = addArraySkuUniqueness($source);
    }

    return $source;
}

function transformAssertBoundaryMigration(string $change, string $source): string
{
    if ($change === 'optional-unit-price') {
        $source = str_replace('unitPrice:positive-int', 'unitPrice:non-negative-int', $source);
        $source = replaceOnceText(
            $source,
            "                'unitPrice' => Assert::positiveInteger(\$record['unitPrice'] ?? null),",
            "                'unitPrice' => self::nullablePriceAsNonNegativeInteger(\$record['unitPrice'] ?? null),",
        );
        $source = appendMigrationHelper($source, <<<'PHP'
    /** @return non-negative-int */
    private static function nullablePriceAsNonNegativeInteger(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }
        $value = Assert::integer($value);
        if ($value < 0) {
            throw new GuaranteeInputError('boundary', 'Expected non-negative integer unitPrice');
        }

        return $value;
    }

PHP);
    } elseif ($change === 'decimal-unit-price') {
        $source = replaceOnceText(
            $source,
            "                'unitPrice' => Assert::positiveInteger(\$record['unitPrice'] ?? null),",
            "                'unitPrice' => self::decimalStringToMinorUnits(\$record['unitPrice'] ?? null, \$index),",
        );
        $source = appendMigrationHelper($source, decimalHelperSource());
    } elseif ($change === 'strict-sku-format') {
        $source = replaceOnceText(
            $source,
            "                'sku' => Assert::stringNotEmpty(\$record['sku'] ?? null),",
            "                'sku' => self::strictSku(\$record['sku'] ?? null),",
        );
        $source = appendMigrationHelper($source, <<<'PHP'
    /** @return non-empty-string */
    private static function strictSku(mixed $value): string
    {
        $value = Assert::stringNotEmpty($value);
        Assert::that(preg_match('/^sku-\d{4}$/', $value) === 1, 'Expected sku- followed by four digits');

        return $value;
    }

PHP);
    } elseif ($change === 'unique-sku-consumer') {
        $source = addArraySkuUniqueness($source);
    }

    return $source;
}

function transformLocalBoundaryMigration(string $change, string $source): string
{
    if ($change === 'optional-unit-price') {
        $source = str_replace('unitPrice:positive-int', 'unitPrice:non-negative-int', $source);
        $source = replaceOnceText(
            $source,
            "                'unitPrice' => self::asPositiveInteger(\$record['unitPrice'] ?? null, \$index, 'unitPrice'),",
            "                'unitPrice' => self::asNonNegativeInteger(\$record['unitPrice'] ?? null, \$index, 'unitPrice'),",
        );
        $source = appendMigrationHelper($source, <<<'PHP'
    /** @return non-negative-int */
    private static function asNonNegativeInteger(mixed $value, int $index, string $field): int
    {
        if ($value === null) {
            return 0;
        }
        if (!is_int($value) || $value < 0) {
            throw new GuaranteeInputError('boundary', "Record {$index} has invalid {$field}");
        }

        return $value;
    }

PHP);
    } elseif ($change === 'decimal-unit-price') {
        $source = replaceOnceText(
            $source,
            "                'unitPrice' => self::asPositiveInteger(\$record['unitPrice'] ?? null, \$index, 'unitPrice'),",
            "                'unitPrice' => self::decimalStringToMinorUnits(\$record['unitPrice'] ?? null, \$index),",
        );
        $source = appendMigrationHelper($source, decimalHelperSource());
    } elseif ($change === 'strict-sku-format') {
        $source = replaceOnceText(
            $source,
            "        if (!is_string(\$value) || \$value === '') {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has invalid {\$field}\");\n        }",
            "        if (!is_string(\$value) || \$value === '') {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has invalid {\$field}\");\n        }\n        if (\$field === 'sku' && preg_match('/^sku-\\d{4}\$/', \$value) !== 1) {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} violates the sku format\");\n        }",
        );
    } elseif ($change === 'unique-sku-consumer') {
        $source = addArraySkuUniqueness($source);
    }

    return $source;
}

function transformDefensiveMigration(string $change, string $source): string
{
    if ($change === 'optional-unit-price') {
        $source = str_replace(
            "        if (!is_int(\$unitPrice) || \$unitPrice < 1) {\n            throw new GuaranteeInputError('consumer', \"Record {\$index} has no positive integer unitPrice\");\n        }",
            "        if (\$unitPrice === null) {\n            \$unitPrice = 0;\n        }\n        if (!is_int(\$unitPrice) || \$unitPrice < 0) {\n            throw new GuaranteeInputError('consumer', \"Record {\$index} has no non-negative integer unitPrice\");\n        }",
            $source,
        );
    } elseif ($change === 'decimal-unit-price') {
        $source = str_replace(
            "        if (!is_int(\$unitPrice) || \$unitPrice < 1) {\n            throw new GuaranteeInputError('consumer', \"Record {\$index} has no positive integer unitPrice\");\n        }",
            "        \$unitPrice = self::decimalStringToMinorUnits(\$unitPrice, \$index);",
            $source,
        );
        $source = appendMigrationHelper($source, decimalHelperSource());
    } elseif ($change === 'strict-sku-format') {
        $source = str_replace(
            "        if (!is_string(\$sku) || \$sku === '') {\n            throw new GuaranteeInputError('consumer', \"Record {\$index} has no non-empty string sku\");\n        }",
            "        if (!is_string(\$sku) || \$sku === '') {\n            throw new GuaranteeInputError('consumer', \"Record {\$index} has no non-empty string sku\");\n        }\n        if (preg_match('/^sku-\\d{4}\$/', \$sku) !== 1) {\n            throw new GuaranteeInputError('consumer', \"Record {\$index} violates the sku format\");\n        }",
            $source,
        );
    } elseif ($change === 'unique-sku-consumer') {
        $needle = "            \$labels[] = \$sku . ':' . \$quantity;";
        $replacement = "            \$seenSkus ??= [];\n            if (isset(\$seenSkus[\$sku])) {\n                throw new GuaranteeInputError('consumer', \"Record {\$index} duplicates sku {\$sku}\");\n            }\n            \$seenSkus[\$sku] = true;\n" . $needle;
        $source = replaceOnceText($source, $needle, $replacement);
    }

    return $source;
}

function transformDtoPipelineMigration(string $change, string $source): string
{
    if ($change === 'unique-sku-consumer') {
        $needle = "            \$labels[] = \$record->sku . ':' . \$record->quantity;";
        $replacement = "            \$seenSkus ??= [];\n            if (isset(\$seenSkus[\$record->sku])) {\n                throw new \\HeavyWorld\\GuaranteePropagation\\Support\\GuaranteeInputError('consumer', 'Duplicate sku in label consumer');\n            }\n            \$seenSkus[\$record->sku] = true;\n" . $needle;
        return replaceOnceText($source, $needle, $replacement);
    }

    return $source;
}

function transformOrderRecordMigration(string $change, string $source): string
{
    if ($change === 'optional-unit-price') {
        $source = replaceOnceText(
            $source,
            "        if (\$unitPrice < 1) {\n            throw new GuaranteeInputError('boundary', 'Record unitPrice must be a positive integer');\n        }",
            "        if (\$unitPrice < 0) {\n            throw new GuaranteeInputError('boundary', 'Record unitPrice must be a non-negative integer');\n        }",
        );
        $source = replaceOnceText(
            $source,
            "        if (!array_key_exists('unitPrice', \$record) || !is_int(\$record['unitPrice'])) {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has no integer unitPrice\");\n        }",
            "        if (!array_key_exists('unitPrice', \$record) || (!is_int(\$record['unitPrice']) && \$record['unitPrice'] !== null)) {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has no nullable integer unitPrice\");\n        }",
        );
        $source = replaceOnceText(
            $source,
            "            return new self(\$record['sku'], \$record['quantity'], \$record['unitPrice']);",
            "            return new self(\$record['sku'], \$record['quantity'], \$record['unitPrice'] ?? 0);",
        );
    } elseif ($change === 'decimal-unit-price') {
        $source = replaceOnceText(
            $source,
            "        if (!array_key_exists('unitPrice', \$record) || !is_int(\$record['unitPrice'])) {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has no integer unitPrice\");\n        }",
            "        if (!array_key_exists('unitPrice', \$record)) {\n            throw new GuaranteeInputError('boundary', \"Record {\$index} has no unitPrice\");\n        }\n        \$unitPrice = self::decimalStringToMinorUnits(\$record['unitPrice'], \$index);",
        );
        $source = replaceOnceText(
            $source,
            "            return new self(\$record['sku'], \$record['quantity'], \$record['unitPrice']);",
            "            return new self(\$record['sku'], \$record['quantity'], \$unitPrice);",
        );
        $source = appendMigrationHelper($source, decimalHelperSource());
    } elseif ($change === 'strict-sku-format') {
        $source = replaceOnceText(
            $source,
            "        if (\$sku === '') {\n            throw new GuaranteeInputError('boundary', 'Record sku must be a non-empty string');\n        }",
            "        if (\$sku === '' || preg_match('/^sku-\\d{4}\$/', \$sku) !== 1) {\n            throw new GuaranteeInputError('boundary', 'Record sku must match the strict sku format');\n        }",
        );
    }

    return $source;
}

function addArraySkuUniqueness(string $source): string
{
    $source = replaceOnceText(
        $source,
        "        \$labels = [];\n        foreach",
        "        \$labels = [];\n        \$seenSkus = [];\n        foreach",
    );
    $needle = "            \$labels[] = \$record['sku'] . ':' . \$record['quantity'];";
    $replacement = "            if (isset(\$seenSkus[\$record['sku']])) {\n                throw new \\HeavyWorld\\GuaranteePropagation\\Support\\GuaranteeInputError('consumer', 'Duplicate sku in label consumer');\n            }\n            \$seenSkus[\$record['sku']] = true;\n" . $needle;

    return replaceOnceText($source, $needle, $replacement);
}

function decimalHelperSource(): string
{
    return <<<'PHP'
    /** @return positive-int */
    private static function decimalStringToMinorUnits(mixed $value, int $index): int
    {
        $matches = [];
        if (!is_string($value) || preg_match('/^(\d+)\.(\d{2})$/', $value, $matches) !== 1) {
            throw new \HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError('boundary', "Record {$index} has no decimal unitPrice");
        }
        $minorUnits = ((int)$matches[1] * 100) + (int)$matches[2];
        if ($minorUnits < 1) {
            throw new \HeavyWorld\GuaranteePropagation\Support\GuaranteeInputError('boundary', "Record {$index} has no positive unitPrice");
        }

        return $minorUnits;
    }

PHP;
}

function appendMigrationHelper(string $source, string $helper): string
{
    $needle = "    public static function narrowingCalls";
    if (str_contains($source, $needle)) {
        return replaceOnceText($source, $needle, $helper . $needle);
    }

    $pos = strrpos($source, "}");
    if ($pos === false) {
        throw new RuntimeException('Migration helper insertion point missing');
    }

    return substr($source, 0, $pos) . $helper . substr($source, $pos);
}

function replaceOnceText(string $source, string $needle, string $replacement): string
{
    if (!str_contains($source, $needle)) {
        throw new RuntimeException('Migration anchor missing: ' . substr(str_replace("\n", ' ', $needle), 0, 120));
    }
    $pos = strpos($source, $needle);

    return substr($source, 0, $pos) . $replacement . substr($source, $pos + strlen($needle));
}

function rewriteMigrationNamespace(string $source, string $namespace): string
{
    $source = str_replace('namespace HeavyWorld\\GuaranteePropagation\\Pipelines;', "namespace {$namespace};", $source);
    $source = str_replace('namespace HeavyWorld\\GuaranteePropagation\\Dto;', "namespace {$namespace};", $source);
    $source = str_replace('HeavyWorld\\GuaranteePropagation\\Dto\\OrderRecord', $namespace . '\\OrderRecord', $source);

    return $source;
}

/** @param class-string $class */
function shortClassName(string $class): string
{
    $parts = explode('\\', $class);
    return (string)end($parts);
}

/** @param class-string $class @param list<mixed> $records @return array<string,mixed> */
function executeSimpleProcess(string $class, array $records): array
{
    $warnings = [];
    set_error_handler(function (int $type, string $message) use (&$warnings): bool {
        if (($type & error_reporting()) !== 0) {
            $warnings[] = $message;
        }
        return true;
    });
    try {
        return [
            'outcome' => count($warnings) === 0 ? 'accepted' : 'accepted-with-warnings',
            'warnings' => count($warnings),
            'exception' => null,
            'result' => $class::process($records),
        ];
    } catch (Throwable $e) {
        return [
            'outcome' => $e instanceof GuaranteeInputError ? 'rejected-contract' : 'php-incidental-error',
            'warnings' => count($warnings),
            'exception' => $e::class,
            'result' => null,
        ];
    } finally {
        restore_error_handler();
    }
}

/** @param array<string,mixed> $execution @return array<string,mixed> */
function migrationRuntimeOutcome(array $execution, string $expectedDigest): array
{
    $digest = CanonicalReference::digest($execution['result'] ?? null);
    return [
        'outcome' => $execution['outcome'],
        'warnings' => $execution['warnings'],
        'exception' => $execution['exception'],
        'canonicalDigestMatch' => $digest === null ? null : $digest === $expectedDigest,
    ];
}

/**
 * Counts unified-diff hunks and classifies each hunk lexically. The category
 * counts are remediation-footprint evidence, not a general complexity metric:
 * a hunk is counted as validation/narrowing, PHPDoc contract or analyzer
 * expectation when at least one changed line carries that kind of contract.
 *
 * @return array{sourceLocationsModified:int,addedLines:int,removedLines:int,validationOrNarrowingLocationsModified:int,phpdocContractLocationsModified:int,analyzerExpectationLocationsModified:int}
 */
function unifiedDiffMetrics(string $before, string $after): array
{
    $dir = sys_get_temp_dir() . '/gp-diff-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir . '/before.php', $before);
    file_put_contents($dir . '/after.php', $after);
    $output = shell_exec('diff -u ' . escapeshellarg($dir . '/before.php') . ' ' . escapeshellarg($dir . '/after.php') . ' 2>/dev/null');
    unlink($dir . '/before.php');
    unlink($dir . '/after.php');
    rmdir($dir);

    $hunks = 0;
    $added = 0;
    $removed = 0;
    $categories = [
        'validationOrNarrowingLocationsModified' => 0,
        'phpdocContractLocationsModified' => 0,
        'analyzerExpectationLocationsModified' => 0,
    ];
    $current = array_fill_keys(array_keys($categories), false);
    $inHunk = false;
    $validationPattern = '/\bAssert::|\bis_(?:int|string|array)\s*\(|preg_match\s*\(|decimalStringToMinorUnits|array_key_exists|seenSkus|positive integer|non-negative integer|sku format|Duplicate sku|nullablePrice|asNonNegativeInteger/';
    $phpdocPattern = '/^\s*\*\s*@(?:param|return)\b|array\{/';
    $analyzerPattern = '/@mago-(?:expect|ignore)\b/';

    $finishHunk = static function () use (&$categories, &$current): void {
        foreach ($current as $category => $present) {
            if ($present) {
                $categories[$category]++;
            }
            $current[$category] = false;
        }
    };

    foreach (explode("\n", (string)$output) as $line) {
        if (str_starts_with($line, '@@ ')) {
            if ($inHunk) {
                $finishHunk();
            }
            $hunks++;
            $inHunk = true;
            continue;
        }
        if (str_starts_with($line, '+') && !str_starts_with($line, '+++')) {
            $added++;
        } elseif (str_starts_with($line, '-') && !str_starts_with($line, '---')) {
            $removed++;
        } else {
            continue;
        }

        $changed = substr($line, 1);
        if (preg_match($validationPattern, $changed) === 1) {
            $current['validationOrNarrowingLocationsModified'] = true;
        }
        if (preg_match($phpdocPattern, $changed) === 1) {
            $current['phpdocContractLocationsModified'] = true;
        }
        if (preg_match($analyzerPattern, $changed) === 1) {
            $current['analyzerExpectationLocationsModified'] = true;
        }
    }
    if ($inHunk) {
        $finishHunk();
    }

    return [
        'sourceLocationsModified' => $hunks,
        'addedLines' => $added,
        'removedLines' => $removed,
    ] + $categories;
}

function normalizedDiagnosticSourceLine(string $path, int $zeroBasedLine): ?string
{
    $lines = @file($path);
    if (!is_array($lines) || !isset($lines[$zeroBasedLine])) {
        return null;
    }

    return preg_replace('/\s+/', ' ', trim($lines[$zeroBasedLine]));
}

/**
 * @param array<string,array<string,mixed>> $files
 * @return array<string,int>
 */
function diagnosticIdentityMultiset(array $files): array
{
    $counts = [];
    foreach ($files as $detail) {
        $issues = $detail['issues'] ?? null;
        if (!is_array($issues)) {
            continue;
        }
        foreach ($issues as $issue) {
            if (!is_array($issue)) {
                continue;
            }
            $normalizedLine = $issue['normalizedLine'] ?? null;
            if (!is_string($normalizedLine) || $normalizedLine === '') {
                $normalizedLine = '<unresolved-source-line>';
            }
            $fileBasename = $issue['fileBasename'] ?? null;
            if (!is_string($fileBasename) || $fileBasename === '') {
                $fileBasename = '<unknown>';
            }
            $code = $issue['code'] ?? null;
            if (!is_string($code) || $code === '') {
                $code = 'unknown';
            }
            $key = $fileBasename . '|' . $code . '|' . $normalizedLine;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
    }

    return $counts;
}

/**
 * Compares diagnostic multisets rather than only their totals. A diagnostic
 * that survives at the same normalized source line is neither introduced nor
 * resolved even when surrounding edits move its line number.
 *
 * @param array<string,array<string,mixed>> $baselineFiles
 * @param array<string,array<string,mixed>> $migrationFiles
 * @return array{introduced:int,resolved:int,introducedIdentities:list<string>,resolvedIdentities:list<string>}
 */
function diagnosticMultisetDelta(array $baselineFiles, array $migrationFiles): array
{
    $before = diagnosticIdentityMultiset($baselineFiles);
    $after = diagnosticIdentityMultiset($migrationFiles);
    $introduced = 0;
    $resolved = 0;
    $introducedIdentities = [];
    $resolvedIdentities = [];
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $keyValue) {
        $key = (string)$keyValue;
        $delta = ($after[$key] ?? 0) - ($before[$key] ?? 0);
        if ($delta > 0) {
            $introduced += $delta;
            $introducedIdentities[] = $delta === 1 ? $key : "{$delta}x {$key}";
        } elseif ($delta < 0) {
            $resolved -= $delta;
            $count = -$delta;
            $resolvedIdentities[] = $count === 1 ? $key : "{$count}x {$key}";
        }
    }

    return [
        'introduced' => $introduced,
        'resolved' => $resolved,
        'introducedIdentities' => $introducedIdentities,
        'resolvedIdentities' => $resolvedIdentities,
    ];
}

/** @return array{files:array<string,array<string,mixed>>} */
function migrationStaticAnalysis(string $root): array
{
    $command = sprintf(
        'cd %s && vendor/bin/mago analyze %s %s --reporting-format json --minimum-fail-level note 2>/dev/null',
        escapeshellarg(dirname(__DIR__)),
        escapeshellarg(dirname(__DIR__) . '/experiments/guarantee-propagation/src'),
        escapeshellarg($root) . ' --skip-ignores',
    );
    $decoded = json_decode((string)shell_exec($command), true);
    $files = [];
    if (!is_array($decoded) || !isset($decoded['issues']) || !is_array($decoded['issues'])) {
        return ['files' => $files];
    }
    foreach ($decoded['issues'] as $issue) {
        if (!is_array($issue)) {
            continue;
        }
        $path = $issue['annotations'][0]['span']['file_id']['path'] ?? null;
        if (!is_string($path)) {
            continue;
        }
        $relative = str_replace(dirname(__DIR__) . '/', '', $path);
        $code = (string)($issue['code'] ?? 'unknown');
        $line = $issue['annotations'][0]['span']['start']['line'] ?? null;
        $files[$relative] ??= ['total' => 0, 'codes' => [], 'issues' => []];
        $files[$relative]['total']++;
        $files[$relative]['codes'][$code] = ($files[$relative]['codes'][$code] ?? 0) + 1;
        $files[$relative]['issues'][] = [
            'code' => $code,
            'fileBasename' => basename($path),
            'normalizedLine' => is_int($line) ? normalizedDiagnosticSourceLine($path, $line) : null,
        ];
    }

    return ['files' => $files];
}
