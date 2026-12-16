<?php

declare(strict_types=1);

namespace HeavyWorld\ScopedCache;

/**
 * Experiment-local scoped cache. The scope is the lifetime of this object.
 * Negative results are cached through an explicit sentinel so missing values
 * are first-class entries. All accounting is structural evidence: hits,
 * misses, invalidations, entries discarded unaffected by a mutation.
 */
final class ScopedCache
{
    private const ABSENT = "\0absent\0";

    /** @var array<string,mixed> */
    private array $entries = [];

    /** @var array<string,true> key => affected by at least one mutation since read */
    private array $affected = [];

    private int $hits = 0;

    private int $misses = 0;

    private int $invalidations = 0;

    private int $unaffectedDiscarded = 0;

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->entries);
    }

    /** @return array{found:bool,value:mixed} */
    public function lookup(string $key): array
    {
        if (!array_key_exists($key, $this->entries)) {
            $this->misses++;
            return ['found' => false, 'value' => null];
        }
        $this->hits++;
        $value = $this->entries[$key];
        return ['found' => true, 'value' => $value === self::ABSENT ? null : $value];
    }

    public function put(string $key, mixed $value): void
    {
        $this->entries[$key] = $value ?? self::ABSENT;
    }

    /** Invalidate one key; $affected records whether the mutation touched what the key holds. */
    public function invalidate(string $key, bool $affected): void
    {
        if (!array_key_exists($key, $this->entries)) {
            return;
        }
        $this->invalidations++;
        if (!$affected) {
            $this->unaffectedDiscarded++;
        }
        unset($this->entries[$key], $this->affected[$key]);
    }

    /** Discard every entry; entries not affected by the mutation count as unaffected discards. */
    public function flushNamespace(): void
    {
        foreach (array_keys($this->entries) as $key) {
            $this->invalidations++;
            if (!isset($this->affected[$key])) {
                $this->unaffectedDiscarded++;
            }
        }
        $this->entries = [];
        // Affected marks describe one mutation event. Once the flush has
        // consumed them they must not classify later, unrelated discards.
        $this->affected = [];
    }

    /** Discard everything without accounting: rollback disposal is safety, not invalidation. */
    public function discardAll(): int
    {
        $count = count($this->entries);
        $this->entries = [];
        $this->affected = [];
        return $count;
    }

    public function markAffected(string $key): void
    {
        $this->affected[$key] = true;
    }

    public function entryCount(): int
    {
        return count($this->entries);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->entries);
    }

    /** @return array{hits:int,misses:int,invalidations:int,unaffectedDiscarded:int,entries:int} */
    public function stats(): array
    {
        return [
            'hits' => $this->hits,
            'misses' => $this->misses,
            'invalidations' => $this->invalidations,
            'unaffectedDiscarded' => $this->unaffectedDiscarded,
            'entries' => count($this->entries),
        ];
    }
}
