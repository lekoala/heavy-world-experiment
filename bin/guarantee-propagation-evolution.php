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
 * @return array<string,mixed>
 */
function contractEvolutionMatrix(array $variants, int $recordCount): array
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

            $rows[] = [
                'change' => $changeName,
                'variant' => $variantName,
                'semantics' => $change['semantics'],
                'necessaryBusinessChange' => $change['necessaryBusinessChange'],
                'transformError' => $transformError,
                'footprint' => $footprint,
                'migrationDirectory' => str_replace(dirname(__DIR__) . '/', '', $dir),
                'incompleteMigration' => [
                    'validEvolvedInput' => migrationRuntimeOutcome($incompleteValid, $expectedDigest),
                    'invalidEvolvedInput' => migrationRuntimeOutcome($incompleteInvalid, $expectedDigest),
                ],
                'correctedMigration' => [
                    'validEvolvedInput' => migrationRuntimeOutcome($evolvedValid, $expectedDigest),
                    'invalidEvolvedInput' => migrationRuntimeOutcome($evolvedInvalid, $expectedDigest),
                ],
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
        $row['staticAnalysis'] = [
            'issuesIntroducedInMigrationCopy' => $issues,
            'codes' => $codes,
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
            in_array($variant, ['phpdoc-shape', 'documented-suppression'], true) => transformPassPipelineMigration($change, $source),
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

function transformPassPipelineMigration(string $change, string $source): string
{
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
        $source = appendMigrationHelper($source, decimalHelperSource('self'));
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

function decimalHelperSource(string $prefix = ''): string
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

/** @return array{sourceLocationsModified:int,addedLines:int,removedLines:int} */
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
    foreach (explode("\n", (string)$output) as $line) {
        if (str_starts_with($line, '@@ ')) {
            $hunks++;
        } elseif (str_starts_with($line, '+') && !str_starts_with($line, '+++')) {
            $added++;
        } elseif (str_starts_with($line, '-') && !str_starts_with($line, '---')) {
            $removed++;
        }
    }

    return [
        'sourceLocationsModified' => $hunks,
        'addedLines' => $added,
        'removedLines' => $removed,
    ];
}

/** @return array{files:array<string,array{total:int,codes:array<string,int>}>} */
function migrationStaticAnalysis(string $root): array
{
    $command = sprintf(
        'cd %s && vendor/bin/mago analyze %s %s --reporting-format json --minimum-fail-level note 2>/dev/null',
        escapeshellarg(dirname(__DIR__)),
        escapeshellarg(dirname(__DIR__) . '/experiments/guarantee-propagation/src'),
        escapeshellarg($root),
    );
    $decoded = json_decode((string)shell_exec($command), true);
    $files = [];
    foreach (($decoded['issues'] ?? []) as $issue) {
        $path = $issue['annotations'][0]['span']['file_id']['path'] ?? null;
        if (!is_string($path)) {
            continue;
        }
        $relative = str_replace(dirname(__DIR__) . '/', '', $path);
        $code = (string)($issue['code'] ?? 'unknown');
        $files[$relative] ??= ['total' => 0, 'codes' => []];
        $files[$relative]['total']++;
        $files[$relative]['codes'][$code] = ($files[$relative]['codes'][$code] ?? 0) + 1;
    }

    return ['files' => $files];
}
