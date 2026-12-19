<?php

declare(strict_types=1);

namespace HeavyWorld\GuaranteePropagation\Support;

use RuntimeException;
use Throwable;

final class GuaranteeInputError extends RuntimeException
{
    public function __construct(
        public readonly string $stage,
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
