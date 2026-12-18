<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

use Closure;

/** Retains per-request callbacks to expose closure-captured context lifetime. */
final class CallbackRetainer implements ResetInterface
{
    /** @var list<Closure> */
    private array $callbacks = [];

    public function register(Closure $callback): void
    {
        $this->callbacks[] = $callback;
    }

    public function retainedCount(): int
    {
        return count($this->callbacks);
    }

    public function reset(): void
    {
        $this->callbacks = [];
    }
}
