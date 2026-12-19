<?php

declare(strict_types=1);

namespace HeavyWorld\ObservationTax;

use RuntimeException;

/**
 * Deterministic tight-loop probe. The redundant workload performs the same
 * normalization twice and verifies equality, preserving the exact checksum of
 * the reference workload while injecting a localized performance defect.
 */
final class ObservedLoop
{
    /** @return list<string> */
    public static function items(int $iterations): array
    {
        $items = [];
        for ($i = 0; $i < $iterations; $i++) {
            $items[] = sprintf('  ITEM-%05d-%s  ', $i, str_repeat('x', 8 + ($i % 17)));
        }
        return $items;
    }

    /** @param list<string> $items */
    public static function checksum(array $items, string $workload, LoopObservationState $observation): int
    {
        return match ($workload) {
            'loop-reference' => self::run($items, false, $observation),
            'loop-redundant-normalization' => self::run($items, true, $observation),
            default => throw new RuntimeException('Unknown loop workload: ' . $workload),
        };
    }

    /** @param list<string> $items */
    private static function run(array $items, bool $redundant, LoopObservationState $observation): int
    {
        if ($observation->detailed) {
            return self::runDetailed($items, $redundant, $observation);
        }
        if ($observation->strategy === 'o2') {
            return self::runLightweight($items, $redundant, $observation);
        }

        $checksum = 0;
        foreach ($items as $item) {
            $normalized = self::normalize($item);
            if ($redundant) {
                self::assertSameNormalization(self::normalize($item), $normalized);
            }
            $checksum = self::mix($checksum, $normalized);
        }
        return $checksum;
    }

    /** @param list<string> $items */
    private static function runLightweight(array $items, bool $redundant, LoopObservationState $observation): int
    {
        $checksum = 0;
        foreach ($items as $item) {
            $observation->lightweightItem();
            $normalized = self::normalize($item);
            if ($redundant) {
                self::assertSameNormalization(self::normalize($item), $normalized);
            }
            $checksum = self::mix($checksum, $normalized);
        }
        return $checksum;
    }

    /** @param list<string> $items */
    private static function runDetailed(array $items, bool $redundant, LoopObservationState $observation): int
    {
        $checksum = 0;
        foreach ($items as $item) {
            $itemStarted = (float) hrtime(true);
            $normalizeStarted = (float) hrtime(true);
            $normalized = self::normalize($item);
            $observation->detailedOperation('normalize', $normalizeStarted);
            if ($redundant) {
                $duplicateStarted = (float) hrtime(true);
                $duplicate = self::normalize($item);
                $observation->detailedOperation('normalize', $duplicateStarted);
                self::assertSameNormalization($duplicate, $normalized);
            }
            $checksum = self::mix($checksum, $normalized);
            $observation->detailedOperation('item', $itemStarted);
        }
        return $checksum;
    }

    private static function assertSameNormalization(string $duplicate, string $normalized): void
    {
        if ($duplicate !== $normalized) {
            throw new RuntimeException('Non-deterministic normalization');
        }
    }

    private static function normalize(string $value): string
    {
        return strtolower(trim($value));
    }

    private static function mix(int $checksum, string $value): int
    {
        return (($checksum * 33) + crc32($value)) & 0x7fff_ffff;
    }
}
