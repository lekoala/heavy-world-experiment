<?php

declare(strict_types=1);

namespace HeavyWorld\MemoizationCost;

/**
 * Experiment-local scoped memoization. The scope is the lifetime of this
 * object: entries never outlive it, there is no invalidation machinery and no
 * shared state. It exists to make the demand/origin distinction measurable,
 * not to be a reusable cache package.
 */
final class ScopedMemoizer
{
    /** @var array<string,mixed> */
    private array $entries = [];

    private int $lookups = 0;

    private int $hits = 0;

    private int $misses = 0;

    /** @param callable():mixed $loader */
    public function remember(string $key, callable $loader): mixed
    {
        $this->lookups++;
        if (array_key_exists($key, $this->entries)) {
            $this->hits++;
            return $this->entries[$key];
        }
        $this->misses++;
        $value = $loader();
        $this->entries[$key] = $value;
        return $value;
    }

    /** @return array{lookups:int,hits:int,misses:int,entries:int} */
    public function stats(): array
    {
        return [
            'lookups' => $this->lookups,
            'hits' => $this->hits,
            'misses' => $this->misses,
            'entries' => count($this->entries),
        ];
    }
}
