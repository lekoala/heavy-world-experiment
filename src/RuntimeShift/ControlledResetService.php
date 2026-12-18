<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

use RuntimeException;

final class ControlledResetService implements ResetInterface
{
    private bool $failNext = false;
    public int $resetCount = 0;

    public function failNext(): void
    {
        $this->failNext = true;
    }

    public function reset(): void
    {
        $this->resetCount++;
        if ($this->failNext) {
            $this->failNext = false;
            throw new RuntimeException('Injected reset failure');
        }
    }
}
