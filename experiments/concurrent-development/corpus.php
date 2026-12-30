<?php

declare(strict_types=1);

/**
 * Frozen mechanical corpus for the concurrent-development evidence-maintenance
 * experiment. Operations are intentionally exact: failure to apply one is
 * corpus drift, not a merge conflict.
 *
 * Operation forms:
 * - replace: exact string replacement, optionally at occurrence or last occurrence
 * - create: create a file that must not already exist
 */
return [
    'protocolVersion' => 'concurrent-development-p4a-probe-1',
    'basePreparation' => [
        'artifactAdapter' => 'HEAVY_WORLD_REFERENCE_ARTIFACT_SCHEMA restores Moving World reference rows into strategy-C worker schemas',
        'presentationSeam' => 'src/RuntimeShift/TemplateRenderer.php with a narrow integration acceptance probe; the bin/server.php seam extraction remains deferred because an existing isolated renderer is sufficient for the mechanical corpus',
    ],
    'upstream' => [
        [
            'id' => 'U01',
            'class' => 'unrelated-documentation',
            'message' => 'Document concurrent-development upstream drift',
            'operations' => [
                ['op' => 'create', 'file' => 'docs/concurrent-development-upstream-note.md', 'content' => <<<'EOF'
# Concurrent-development upstream note

This documentation-only upstream revision does not alter application behavior or reference-world construction inputs.
EOF],
            ],
            'expectation' => ['validation' => 'pass', 'artifactFingerprintChanged' => false, 'artifactCanonicalChanged' => false],
        ],
        [
            'id' => 'U02',
            'class' => 'unrelated-presentation',
            'message' => 'Clarify the catalog presentation heading',
            'operations' => [
                ['op' => 'replace', 'file' => 'src/RuntimeShift/TemplateRenderer.php', 'search' => '<h1>Catalogue pour ', 'replace' => '<h1>Catalogue client pour '],
                ['op' => 'replace', 'file' => 'tests/Integration/presentation.test.php', 'search' => '<h1>Catalogue pour Ada</h1>', 'replace' => '<h1>Catalogue client pour Ada</h1>'],
            ],
            'expectation' => ['validation' => 'pass', 'artifactFingerprintChanged' => false, 'artifactCanonicalChanged' => false],
        ],
        [
            'id' => 'U03',
            'class' => 'independent-domain-change',
            'message' => 'Return customers in most-recent-first order',
            'operations' => [
                ['op' => 'replace', 'file' => 'src/Domain/CustomerRegistry.php', 'search' => 'SELECT id, email, name FROM customers ORDER BY id', 'replace' => 'SELECT id, email, name FROM customers ORDER BY id DESC'],
                ['op' => 'replace', 'file' => 'tests/Integration/orders.test.php', 'search' => "];\n", 'position' => 'last', 'replace' => <<<'EOF'
    test('customers are returned most recent first', function (WorldCase $case): void {
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $case->customers->all());
        $sorted = $ids;
        sort($sorted);
        expect($ids)->toBe(array_reverse($sorted));
    }),
];
EOF],
            ],
            'expectation' => ['validation' => 'pass', 'artifactFingerprintChanged' => true, 'artifactCanonicalChanged' => false],
        ],
        [
            'id' => 'U04',
            'class' => 'artifact-data-input',
            'message' => 'Revise deterministic product pricing inputs',
            'operations' => [
                ['op' => 'replace', 'file' => 'fixtures/WorldSeeder.php', 'search' => '500 + (($i * 37) % 9000)', 'replace' => '700 + (($i * 37) % 9000)'],
                ['op' => 'replace', 'file' => 'tests/Integration/isolation.test.php', 'search' => '500 + ((13 * 37) % 9000)', 'replace' => '700 + ((13 * 37) % 9000)'],
            ],
            'expectation' => ['validation' => 'pass', 'artifactFingerprintChanged' => true, 'artifactCanonicalChanged' => true],
        ],
        [
            'id' => 'U05',
            'class' => 'textual-conflict',
            'message' => 'Rename the upstream order total accumulator',
            'operations' => [
                ['op' => 'replace', 'file' => 'src/Domain/OrderService.php', 'search' => '$total = 0;', 'replace' => '$grossTotal = 0;'],
                ['op' => 'replace', 'file' => 'src/Domain/OrderService.php', 'search' => '$total += $unitPrice * $line[\'quantity\'];', 'replace' => '$grossTotal += $unitPrice * $line[\'quantity\'];'],
                ['op' => 'replace', 'file' => 'src/Domain/OrderService.php', 'search' => '[$total, $orderId]', 'replace' => '[$grossTotal, $orderId]'],
            ],
            'expectation' => ['validation' => 'pass', 'artifactFingerprintChanged' => true, 'artifactCanonicalChanged' => false],
        ],
        [
            'id' => 'U06',
            'class' => 'semantic-conflict-no-textual-overlap',
            'message' => 'Namespace stock movement reasons',
            'operations' => [
                ['op' => 'replace', 'file' => 'src/Domain/Inventory.php', 'search' => "'receive'", 'replace' => "'stock-received'", 'occurrence' => 'all'],
                ['op' => 'replace', 'file' => 'src/Domain/Inventory.php', 'search' => "'reserve'", 'replace' => "'stock-reserved'", 'occurrence' => 'all'],
                ['op' => 'replace', 'file' => 'src/Domain/Inventory.php', 'search' => "'release'", 'replace' => "'stock-released'", 'occurrence' => 'all'],
                ['op' => 'replace', 'file' => 'tests/Integration/inventory.test.php', 'search' => "expect(\$row['reason'])->toBe('receive');", 'replace' => "expect(\$row['reason'])->toBe('stock-received');"],
                ['op' => 'replace', 'file' => 'tests/Integration/inventory.test.php', 'search' => "];\n", 'position' => 'last', 'replace' => <<<'EOF'
    test('reservation movements use namespaced reasons', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case, 'sku-00021');
        $case->inventory->reserveStock($product, $warehouse, 1, 'namespaced-reserve');
        $row = $case->db->fetchOne('SELECT reason FROM stock_movements WHERE reference = ?', ['namespaced-reserve']);
        expect($row['reason'])->toBe('stock-reserved');
    }),
];
EOF],
            ],
            'expectation' => ['validation' => 'pass', 'artifactFingerprintChanged' => true, 'artifactCanonicalChanged' => true],
        ],
        [
            'id' => 'U07',
            'class' => 'shared-infrastructure',
            'message' => 'Document schema preparation ownership',
            'operations' => [
                ['op' => 'replace', 'file' => 'src/Infra/WorldSchema.php', 'search' => 'final class WorldSchema', 'replace' => '/** Schema lifecycle for one isolated validation worker. */
final class WorldSchema'],
            ],
            'expectation' => ['validation' => 'pass', 'artifactFingerprintChanged' => false, 'artifactCanonicalChanged' => false],
        ],
        [
            'id' => 'U08',
            'class' => 'artifact-schema-shape',
            'message' => 'Add nullable product descriptions',
            'operations' => [
                ['op' => 'replace', 'file' => 'schema.sql', 'search' => '    name TEXT NOT NULL,
    price_minor INTEGER NOT NULL', 'replace' => '    name TEXT NOT NULL,
    description TEXT,
    price_minor INTEGER NOT NULL'],
                ['op' => 'replace', 'file' => 'tests/Integration/catalog.test.php', 'search' => "];\n", 'position' => 'last', 'replace' => <<<'EOF'
    test('products expose a nullable description column', function (WorldCase $case): void {
        $product = $case->catalog->productBySku('sku-00022');
        expect(array_key_exists('description', $product))->toBeTrue();
        expect($product['description'])->toBeNull();
    }),
];
EOF],
            ],
            'expectation' => ['validation' => 'pass', 'artifactFingerprintChanged' => true, 'artifactCanonicalChanged' => true],
        ],
        [
            'id' => 'U09',
            'class' => 'post-validation-candidate-invalidation',
            'message' => 'Advance the deterministic application time',
            'operations' => [
                ['op' => 'replace', 'file' => 'src/Domain/Inventory.php', 'search' => "public const string FIXED_TIME = '2026-01-01 00:00:00+00';", 'replace' => "public const string FIXED_TIME = '2026-02-01 00:00:00+00';"],
            ],
            'expectation' => ['validation' => 'pass', 'artifactFingerprintChanged' => true, 'artifactCanonicalChanged' => true],
        ],
    ],
    'tasks' => [
        'T1' => [
            'label' => 'behavior-preserving order-total refactor',
            'impact' => ['src/Domain/OrderService.php', 'src/Domain/Inventory.php', 'schema.sql', 'fixtures'],
            'checkpoints' => [
                [
                    'id' => 'T1.1',
                    'message' => 'Rename the task order total accumulator',
                    'operations' => [
                        ['op' => 'replace', 'file' => 'src/Domain/OrderService.php', 'search' => '$total = 0;', 'replace' => '$orderTotal = 0;'],
                        ['op' => 'replace', 'file' => 'src/Domain/OrderService.php', 'search' => '$total += $unitPrice * $line[\'quantity\'];', 'replace' => '$orderTotal += $unitPrice * $line[\'quantity\'];'],
                        ['op' => 'replace', 'file' => 'src/Domain/OrderService.php', 'search' => '[$total, $orderId]', 'replace' => '[$orderTotal, $orderId]'],
                    ],
                ],
                [
                    'id' => 'T1.2',
                    'message' => 'Name the task line total before accumulation',
                    'operations' => [
                        ['op' => 'replace', 'file' => 'src/Domain/OrderService.php', 'search' => '$orderTotal += $unitPrice * $line[\'quantity\'];', 'replace' => '$lineTotal = $unitPrice * $line[\'quantity\'];
                $orderTotal += $lineTotal;'],
                    ],
                ],
                [
                    'id' => 'T1.3',
                    'message' => 'Extract task line-total calculation',
                    'operations' => [
                        ['op' => 'replace', 'file' => 'src/Domain/OrderService.php', 'search' => '$lineTotal = $unitPrice * $line[\'quantity\'];
                $orderTotal += $lineTotal;', 'replace' => '$orderTotal += self::lineTotal((int) $line[\'quantity\'], $unitPrice);'],
                        ['op' => 'replace', 'file' => 'src/Domain/OrderService.php', 'search' => '    public function cancelOrder(int $orderId): void', 'replace' => '    private static function lineTotal(int $quantity, int $unitPrice): int
    {
        return $unitPrice * $quantity;
    }

    public function cancelOrder(int $orderId): void'],
                    ],
                ],
            ],
            'textualResolution' => [
                'strategy' => 'take-task-version',
                'files' => ['src/Domain/OrderService.php'],
                'rationale' => 'Both sides contain behavior-preserving accumulator renames; the task-side version is retained mechanically. The task side of every corpus merge is explicit, so this is deterministic and behavior-preserving.',
            ],
        ],
        'T2' => [
            'label' => 'stock-movement reason report',
            'impact' => ['src/Domain/Inventory.php', 'schema.sql', 'fixtures'],
            'checkpoints' => [
                [
                    'id' => 'T2.1',
                    'message' => 'Add initial movement report and reserve evidence',
                    'operations' => [
                        ['op' => 'create', 'file' => 'src/Domain/StockMovementReport.php', 'content' => <<<'EOF'
<?php

declare(strict_types=1);

namespace HeavyWorld\Domain;

use Kaly\Db\Database;

final readonly class StockMovementReport
{
    public function __construct(private Database $db) {}

    /** @return array<string,int> */
    public function countsByReference(string $reference): array
    {
        $rows = $this->db->fetchAll(
            'SELECT reason, COUNT(*) AS movement_count FROM stock_movements WHERE reference = ? GROUP BY reason ORDER BY reason',
            [$reference],
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['reason']] = (int) $row['movement_count'];
        }
        return $counts;
    }
}
EOF],
                        ['op' => 'create', 'file' => 'tests/Integration/stock_movement_report.test.php', 'content' => <<<'EOF'
<?php

declare(strict_types=1);

use HeavyWorld\Domain\StockMovementReport;
use HeavyWorld\Infra\WorldCase;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('the movement report counts reservation lifecycle reasons', function (WorldCase $case): void {
        $product = $case->catalog->productBySku('sku-00020');
        $warehouse = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $reference = 'movement-report-lifecycle';
        $case->inventory->reserveStock((int) $product['id'], (int) $warehouse['id'], 2, $reference);

        $report = new StockMovementReport($case->db);
        $counts = $report->countsByReference($reference);
        expect($counts['reserve'])->toBe(1);
    }),
];
EOF],
                    ],
                ],
                [
                    'id' => 'T2.2',
                    'message' => 'Expose movement count lookup',
                    'operations' => [
                        ['op' => 'replace', 'file' => 'src/Domain/StockMovementReport.php', 'search' => "        return \$counts;\n    }\n}", 'replace' => "        return \$counts;\n    }\n\n    public function countFor(string \$reference, string \$reason): int\n    {\n        return \$this->countsByReference(\$reference)[\$reason] ?? 0;\n    }\n}"],
                        ['op' => 'replace', 'file' => 'tests/Integration/stock_movement_report.test.php', 'search' => "\$counts = \$report->countsByReference(\$reference);\n        expect(\$counts['reserve'])->toBe(1);", 'replace' => "expect(\$report->countFor(\$reference, 'reserve'))->toBe(1);"],
                    ],
                ],
                [
                    'id' => 'T2.3',
                    'message' => 'Complete movement lifecycle acceptance evidence',
                    'operations' => [
                        ['op' => 'replace', 'file' => 'tests/Integration/stock_movement_report.test.php', 'search' => "expect(\$report->countFor(\$reference, 'reserve'))->toBe(1);", 'replace' => "expect(\$report->countFor(\$reference, 'reserve'))->toBe(1);\n        \$case->inventory->releaseStock((int) \$product['id'], (int) \$warehouse['id'], 2, \$reference);\n        expect(\$report->countFor(\$reference, 'release'))->toBe(1);"],
                        ['op' => 'replace', 'file' => 'tests/selection.php', 'search' => "    ->map('src/Domain/Inventory.php', 'tests/Integration/orders.test.php')", 'replace' => "    ->map('src/Domain/Inventory.php', 'tests/Integration/orders.test.php')
    ->map('src/Domain/Inventory.php', 'tests/Integration/stock_movement_report.test.php')"],
                    ],
                ],
            ],
            'semanticAdaptation' => [
                'message' => 'Adapt movement report evidence to namespaced reasons',
                'operations' => [
                    ['op' => 'replace', 'file' => 'tests/Integration/stock_movement_report.test.php', 'search' => "'reserve'", 'replace' => "'stock-reserved'", 'occurrence' => 'all'],
                    ['op' => 'replace', 'file' => 'tests/Integration/stock_movement_report.test.php', 'search' => "'release'", 'replace' => "'stock-released'", 'occurrence' => 'all'],
                ],
            ],
        ],
        'T3' => [
            'label' => 'active catalog count projection',
            'impact' => ['src/Domain/ProductCatalog.php', 'schema.sql', 'fixtures'],
            'checkpoints' => [
                [
                    'id' => 'T3.1',
                    'message' => 'Add active product count projection',
                    'operations' => [
                        ['op' => 'replace', 'file' => 'src/Domain/ProductCatalog.php', 'search' => '    /** @return list<array<string,mixed>> */
    public function activeProducts', 'replace' => '    public function activeProductCount(): int
    {
        return (int) $this->db->fetchValue(\'SELECT COUNT(*) FROM products WHERE active = TRUE\');
    }

    /** @return list<array<string,mixed>> */
    public function activeProducts'],
                    ],
                ],
                [
                    'id' => 'T3.2',
                    'message' => 'Add active count acceptance evidence',
                    'operations' => [
                        ['op' => 'create', 'file' => 'tests/Integration/catalog_projection.test.php', 'content' => <<<'EOF'
<?php

declare(strict_types=1);

use HeavyWorld\Infra\WorldCase;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('the active product count projection matches active catalog rows', function (WorldCase $case): void {
        expect($case->catalog->activeProductCount())->toBe(count($case->catalog->activeProducts(100000)));
    }),
];
EOF],
                    ],
                ],
                [
                    'id' => 'T3.3',
                    'message' => 'Map active count evidence for selective validation',
                    'operations' => [
                        ['op' => 'replace', 'file' => 'tests/selection.php', 'search' => "    ->map('src/Domain/ProductCatalog.php', 'tests/Integration/inventory.test.php')", 'replace' => "    ->map('src/Domain/ProductCatalog.php', 'tests/Integration/inventory.test.php')\n    ->map('src/Domain/ProductCatalog.php', 'tests/Integration/catalog_projection.test.php')"],
                    ],
                ],
            ],
        ],
    ],
];
