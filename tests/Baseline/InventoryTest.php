<?php

declare(strict_types=1);

namespace HeavyWorld\Baseline;

use HeavyWorld\Baseline\Support\HeavyWorldTestCase;
use HeavyWorld\Domain\Inventory;
use RuntimeException;

final class InventoryTest extends HeavyWorldTestCase
{
    /** @return array{int,int,int} */
    private function ids(string $sku = 'sku-00002'): array
    {
        $product = $this->case->catalog->productBySku($sku);
        $first = $this->case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-00']);
        $second = $this->case->db->fetchOne('SELECT id FROM warehouses WHERE code = ?', ['wh-01']);
        return [(int) $product['id'], (int) $first['id'], (int) $second['id']];
    }

    public function testReceptionIncreasesAvailableStock(): void
    {
        [$product, $warehouse] = $this->ids();
        $before = $this->case->inventory->available($product, $warehouse);
        $this->case->inventory->receiveStock($product, $warehouse, 7, 'test-receive');
        self::assertSame($before + 7, $this->case->inventory->available($product, $warehouse));
    }

    public function testReservationDecreasesAvailableStock(): void
    {
        [$product, $warehouse] = $this->ids('sku-00003');
        $before = $this->case->inventory->available($product, $warehouse);
        $this->case->inventory->reserveStock($product, $warehouse, 4, 'test-reserve');
        self::assertSame($before - 4, $this->case->inventory->available($product, $warehouse));
    }

    public function testExcessiveReservationIsRejected(): void
    {
        [$product, $warehouse] = $this->ids('sku-00004');
        $before = $this->case->inventory->available($product, $warehouse);
        try {
            $this->case->inventory->reserveStock($product, $warehouse, $before + 1, 'test-excess');
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Insufficient', $error->getMessage());
        }
        self::assertSame($before, $this->case->inventory->available($product, $warehouse));
    }

    public function testReleasingReservationRestoresAvailability(): void
    {
        [$product, $warehouse] = $this->ids('sku-00005');
        $before = $this->case->inventory->available($product, $warehouse);
        $this->case->inventory->reserveStock($product, $warehouse, 5, 'test-release');
        $this->case->inventory->releaseStock($product, $warehouse, 5, 'test-release');
        self::assertSame($before, $this->case->inventory->available($product, $warehouse));
    }

    public function testTransferPreservesTotalStockAcrossWarehouses(): void
    {
        [$product, $from, $to] = $this->ids('sku-00006');
        $totalBefore = $this->case->inventory->available($product, $from) + $this->case->inventory->available($product, $to);
        $this->case->inventory->transferStock($product, $from, $to, 6, 'test-transfer');
        $totalAfter = $this->case->inventory->available($product, $from) + $this->case->inventory->available($product, $to);
        self::assertSame($totalBefore, $totalAfter);
    }

    public function testInvalidTransferLeavesNoMovementRows(): void
    {
        [$product, $from, $to] = $this->ids('sku-00007');
        try {
            $this->case->inventory->transferStock($product, $from, $to, 0, 'test-invalid-transfer');
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Invalid transfer', $error->getMessage());
        }
        self::assertSame(0, $this->case->inventory->movementCount('test-invalid-transfer'));
    }

    public function testZeroReceptionIsRejectedWithoutMovement(): void
    {
        [$product, $warehouse] = $this->ids('sku-00015');
        try {
            $this->case->inventory->receiveStock($product, $warehouse, 0, 'zero-receive');
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('positive', $error->getMessage());
        }
        self::assertSame(0, $this->case->inventory->movementCount('zero-receive'));
    }

    public function testNegativeReceptionIsRejectedWithoutMovement(): void
    {
        [$product, $warehouse] = $this->ids('sku-00016');
        try {
            $this->case->inventory->receiveStock($product, $warehouse, -1, 'negative-receive');
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('positive', $error->getMessage());
        }
        self::assertSame(0, $this->case->inventory->movementCount('negative-receive'));
    }

    public function testZeroReservationIsRejected(): void
    {
        [$product, $warehouse] = $this->ids('sku-00017');
        try {
            $this->case->inventory->reserveStock($product, $warehouse, 0, 'zero-reserve');
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('positive', $error->getMessage());
        }
        self::assertSame(0, $this->case->inventory->movementCount('zero-reserve'));
    }

    public function testReleasingMoreThanReservedIsRejected(): void
    {
        $category = $this->case->db->fetchOne('SELECT id FROM categories WHERE code = ?', ['cat-0000']);
        [, $warehouse] = $this->ids('sku-00018');
        $product = $this->case->catalog->createProduct('release-probe', 'Release probe', (int) $category['id'], 100);
        $this->case->inventory->receiveStock($product, $warehouse, 10, 'release-probe-stock');
        $this->case->inventory->reserveStock($product, $warehouse, 2, 'limited-reserve');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reserved quantity');
        $this->case->inventory->releaseStock($product, $warehouse, 3, 'over-release');
    }

    public function testTransferToSameWarehouseIsInvalid(): void
    {
        [$product, $warehouse] = $this->ids('sku-00019');
        try {
            $this->case->inventory->transferStock($product, $warehouse, $warehouse, 1, 'same-warehouse-transfer');
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Invalid transfer', $error->getMessage());
        }
        self::assertSame(0, $this->case->inventory->movementCount('same-warehouse-transfer'));
    }

    public function testExcessiveTransferLeavesSourceAndDestinationUnchanged(): void
    {
        [$product, $from, $to] = $this->ids('sku-00020');
        $fromBefore = $this->case->inventory->available($product, $from);
        $toBefore = $this->case->inventory->available($product, $to);
        try {
            $this->case->inventory->transferStock($product, $from, $to, $fromBefore + 1, 'excessive-transfer');
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Insufficient', $error->getMessage());
        }
        self::assertSame($fromBefore, $this->case->inventory->available($product, $from));
        self::assertSame($toBefore, $this->case->inventory->available($product, $to));
        self::assertSame(0, $this->case->inventory->movementCount('excessive-transfer'));
    }

    public function testSeededStockMatrixIsComplete(): void
    {
        // Reference-world invariant shared with the kaly isolation scenarios:
        // every product has stock in every warehouse. Both suites must cover
        // it — a fixture-adjacent regression in world construction is
        // otherwise undetectable by the phpunit family.
        self::assertSame(
            $this->case->world->profile->products * $this->case->world->profile->warehouses,
            $this->case->countTable('stock_levels'),
        );
    }

    public function testStockMovementsKeepReasonReferenceAndDeterministicTime(): void
    {
        [$product, $warehouse] = $this->ids('sku-00021');
        $this->case->inventory->receiveStock($product, $warehouse, 3, 'movement-meta');
        $row = $this->case->db->fetchOne('SELECT quantity_delta, reason, created_at = ? AS deterministic_time FROM stock_movements WHERE reference = ?', [
            Inventory::FIXED_TIME,
            'movement-meta',
        ]);
        self::assertSame(3, (int) $row['quantity_delta']);
        self::assertSame('receive', $row['reason']);
        self::assertTrue((bool) $row['deterministic_time']);
    }
}
