<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

/**
 * Prepares a worker-owned object for a new execution cycle.
 *
 * reset() is not close(): reusable resources and stable configuration may be
 * retained, while every temporary cycle-owned value must be discarded.
 */
interface ResetInterface
{
    public function reset(): void;
}
