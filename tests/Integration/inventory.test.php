<?php

declare(strict_types=1);

use HeavyWorld\Infra\WorldCase;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

function inventoryIds(WorldCase $case, string $sku = 'sku-00002'): array
{
    $product = $case->catalog->productBySku($sku);
    $first = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
    $second = $case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-01']);
    return [(int) $product['id'], (int) $first['id'], (int) $second['id']];
}

return [
    test('a reception increases available stock', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case);
        $before = $case->inventory->available($product, $warehouse);
        $case->inventory->receiveStock($product, $warehouse, 7, 'test-receive');
        expect($case->inventory->available($product, $warehouse))->toBe($before + 7);
    }),

    test('a reservation decreases available stock', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case, 'sku-00003');
        $before = $case->inventory->available($product, $warehouse);
        $case->inventory->reserveStock($product, $warehouse, 4, 'test-reserve');
        expect($case->inventory->available($product, $warehouse))->toBe($before - 4);
    }),

    test('an excessive reservation is rejected', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case, 'sku-00004');
        $before = $case->inventory->available($product, $warehouse);
        expect(static fn () => $case->inventory->reserveStock($product, $warehouse, $before + 1, 'test-excess'))
            ->toThrow(RuntimeException::class, 'Insufficient');
        expect($case->inventory->available($product, $warehouse))->toBe($before);
    }),

    test('releasing a reservation restores availability', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case, 'sku-00005');
        $before = $case->inventory->available($product, $warehouse);
        $case->inventory->reserveStock($product, $warehouse, 5, 'test-release');
        $case->inventory->releaseStock($product, $warehouse, 5, 'test-release');
        expect($case->inventory->available($product, $warehouse))->toBe($before);
    }),

    test('a transfer preserves total stock across warehouses', function (WorldCase $case): void {
        [$product, $from, $to] = inventoryIds($case, 'sku-00006');
        $totalBefore = $case->inventory->available($product, $from) + $case->inventory->available($product, $to);
        $case->inventory->transferStock($product, $from, $to, 6, 'test-transfer');
        $totalAfter = $case->inventory->available($product, $from) + $case->inventory->available($product, $to);
        expect($totalAfter)->toBe($totalBefore);
    }),

    test('an invalid transfer leaves no partial movement', function (WorldCase $case): void {
        [$product, $from, $to] = inventoryIds($case, 'sku-00007');
        expect(static fn () => $case->inventory->transferStock($product, $from, $to, 0, 'test-invalid-transfer'))
            ->toThrow(RuntimeException::class, 'Invalid transfer');
        expect($case->inventory->movementCount('test-invalid-transfer'))->toBe(0);
    }),

    test('a zero reception is rejected without a movement', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case, 'sku-00015');
        expect(static fn () => $case->inventory->receiveStock($product, $warehouse, 0, 'zero-receive'))
            ->toThrow(RuntimeException::class, 'positive');
        expect($case->inventory->movementCount('zero-receive'))->toBe(0);
    }),

    test('a negative reception is rejected without a movement', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case, 'sku-00016');
        expect(static fn () => $case->inventory->receiveStock($product, $warehouse, -1, 'negative-receive'))
            ->toThrow(RuntimeException::class, 'positive');
        expect($case->inventory->movementCount('negative-receive'))->toBe(0);
    }),

    test('a zero reservation is rejected', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case, 'sku-00017');
        expect(static fn () => $case->inventory->reserveStock($product, $warehouse, 0, 'zero-reserve'))
            ->toThrow(RuntimeException::class, 'positive');
        expect($case->inventory->movementCount('zero-reserve'))->toBe(0);
    }),

    test('releasing more than the reserved quantity is rejected', function (WorldCase $case): void {
        $category = $case->db->fetchOne('SELECT id FROM categories WHERE code = ?', ['cat-0000']);
        [, $warehouse] = inventoryIds($case, 'sku-00018');
        $product = $case->catalog->createProduct('release-probe', 'Release probe', (int) $category['id'], 100);
        $case->inventory->receiveStock($product, $warehouse, 10, 'release-probe-stock');
        $case->inventory->reserveStock($product, $warehouse, 2, 'limited-reserve');
        expect(static fn () => $case->inventory->releaseStock($product, $warehouse, 3, 'over-release'))
            ->toThrow(RuntimeException::class, 'reserved quantity');
    }),

    test('a transfer to the same warehouse is invalid', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case, 'sku-00019');
        expect(static fn () => $case->inventory->transferStock($product, $warehouse, $warehouse, 1, 'same-warehouse-transfer'))
            ->toThrow(RuntimeException::class, 'Invalid transfer');
        expect($case->inventory->movementCount('same-warehouse-transfer'))->toBe(0);
    }),

    test('an excessive transfer leaves source and destination unchanged', function (WorldCase $case): void {
        [$product, $from, $to] = inventoryIds($case, 'sku-00020');
        $fromBefore = $case->inventory->available($product, $from);
        $toBefore = $case->inventory->available($product, $to);
        expect(static fn () => $case->inventory->transferStock($product, $from, $to, $fromBefore + 1, 'excessive-transfer'))
            ->toThrow(RuntimeException::class, 'Insufficient');
        expect($case->inventory->available($product, $from))->toBe($fromBefore);
        expect($case->inventory->available($product, $to))->toBe($toBefore);
        expect($case->inventory->movementCount('excessive-transfer'))->toBe(0);
    }),

    test('stock movements keep their reason reference and deterministic time', function (WorldCase $case): void {
        [$product, $warehouse] = inventoryIds($case, 'sku-00021');
        $case->inventory->receiveStock($product, $warehouse, 3, 'movement-meta');
        $row = $case->db->fetchOne('SELECT quantity_delta, reason, created_at = ? AS deterministic_time FROM stock_movements WHERE reference = ?', [
            \HeavyWorld\Domain\Inventory::FIXED_TIME,
            'movement-meta',
        ]);
        expect((int) $row['quantity_delta'])->toBe(3);
        expect($row['reason'])->toBe('receive');
        expect((bool) $row['deterministic_time'])->toBeTrue();
    }),
];
