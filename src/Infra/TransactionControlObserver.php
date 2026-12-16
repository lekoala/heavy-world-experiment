<?php

declare(strict_types=1);

namespace HeavyWorld\Infra;

interface TransactionControlObserver
{
    public function recordTransactionControl(string $category, float $durationMs, bool $successful): void;
}
