<?php

declare(strict_types=1);

/**
 * Frozen Moving World revision corpus.
 *
 * Revisions are cumulative search/replace edits applied to a disposable
 * workspace copy. Expectations are qualified hypotheses recorded for analysis;
 * the harness never uses them as correctness ground truth.
 */
return [
    [
        'revision' => 'r00',
        'class' => 'baseline',
        'expectation' => 'initial reference revision',
        'expectedCanonicalChange' => false,
        'edits' => [],
    ],
    [
        'revision' => 'r01',
        'class' => 'documentation',
        'expectation' => 'no effect on reference data or construction',
        'expectedCanonicalChange' => false,
        'edits' => [[
            'file' => 'docs/architecture.md',
            'search' => 'Heavy World Experiment is deliberately small: the application model exists to make fixture and transaction costs measurable, not to demonstrate a reusable framework.',
            'replace' => 'Heavy World Experiment is deliberately small: the application model exists to make fixture and transaction costs measurable, not to demonstrate a reusable framework. This documentation sentence does not change application behavior.',
        ]],
    ],
    [
        'revision' => 'r02',
        'class' => 'presentation-only code',
        'expectation' => 'no effect on reference data; broad fingerprints may still invalidate',
        'expectedCanonicalChange' => false,
        'edits' => [[
            'file' => 'bin/server.php',
            'search' => '<h1>Heavy World</h1>',
            'replace' => '<h1>Heavy World laboratory</h1>',
        ]],
    ],
    [
        'revision' => 'r03',
        'class' => 'independent domain logic',
        'expectation' => 'no effect on reference data; file-granularity scoped fingerprints may invalidate conservatively',
        'expectedCanonicalChange' => false,
        'edits' => [[
            'file' => 'src/Domain/CustomerRegistry.php',
            'search' => 'SELECT id, email, name FROM customers ORDER BY id',
            'replace' => 'SELECT id, email, name FROM customers ORDER BY email, id',
        ]],
    ],
    [
        'revision' => 'r04',
        'class' => 'reference-world inputs',
        'expectation' => 'potentially invalidates reference data',
        'expectedCanonicalChange' => true,
        'edits' => [[
            'file' => 'fixtures/WorldSeeder.php',
            'search' => '500 + (($i * 37) % 9000),',
            'replace' => '500 + (($i * 41) % 9000),',
        ]],
    ],
    [
        'revision' => 'r05',
        'class' => 'service used during seeding',
        'expectation' => 'potentially invalidates reference data',
        'expectedCanonicalChange' => true,
        'edits' => [[
            'file' => 'src/Domain/ProductCatalog.php',
            'search' => '[$categoryId, $sku, $name, $priceMinor],',
            'replace' => '[$categoryId, $sku, $name, $priceMinor + 1],',
        ]],
    ],
    [
        'revision' => 'r06',
        'class' => 'schema migration',
        'expectation' => 'potentially invalidates snapshot compatibility',
        'expectedCanonicalChange' => true,
        'edits' => [[
            'file' => 'schema.sql',
            'search' => "    price_minor INTEGER NOT NULL CHECK (price_minor >= 0),\n    active BOOLEAN NOT NULL DEFAULT TRUE\n);",
            'replace' => "    price_minor INTEGER NOT NULL CHECK (price_minor >= 0),\n    active BOOLEAN NOT NULL DEFAULT TRUE,\n    catalog_note TEXT NULL\n);",
        ]],
    ],
    [
        'revision' => 'r07',
        'class' => 'shared infrastructure',
        'expectation' => 'potentially broad invalidation; this behavior-preserving instance qualifies unnecessary reconstruction',
        'expectedCanonicalChange' => false,
        'edits' => [[
            'file' => 'src/Infra/NestedTransactionBoundary.php',
            'search' => '$run = fn (): mixed => $this->transactions->transactional(static fn (): mixed => $operation());',
            'replace' => '$run = fn (): mixed => $this->transactions->transactional(fn (): mixed => $operation());',
        ]],
    ],
    [
        'revision' => 'r08',
        'class' => 'configuration or dependency revision',
        'expectation' => 'potentially invalidates construction; this metadata-only instance qualifies unnecessary reconstruction',
        'expectedCanonicalChange' => false,
        'edits' => [[
            'file' => 'composer.json',
            'search' => 'A reproducible experiment on integration testing, fixture lifecycles, transaction boundaries, parallelism and SQL performance',
            'replace' => 'A reproducible experiment on integration testing, artifact lifetimes, fixture lifecycles, transaction boundaries, parallelism and SQL performance',
        ]],
    ],
    [
        'revision' => 'r09',
        'class' => 'indirect dependency',
        'expectation' => 'tests completeness of validity tracking; implementation time input changes reference data',
        'expectedCanonicalChange' => true,
        'edits' => [[
            'file' => 'src/Domain/Inventory.php',
            'search' => "public const string FIXED_TIME = '2026-01-01 00:00:00+00';",
            'replace' => "public const string FIXED_TIME = '2026-01-02 00:00:00+00';",
        ]],
    ],
];
