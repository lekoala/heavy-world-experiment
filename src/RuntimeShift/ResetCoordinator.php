<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

use RuntimeException;
use Throwable;

/**
 * Explicit minimal lifecycle orchestration. Registration does not instantiate
 * lazy services; only already realized services are reset.
 */
final class ResetCoordinator
{
    /** @var array<string,ResetInterface> */
    private array $services = [];

    /** @var array<string,callable():ResetInterface> */
    private array $lazyFactories = [];

    /** @var array<string,ResetInterface> */
    private array $realizedLazy = [];

    private bool $unsafe = false;

    public function add(string $id, ResetInterface $service): void
    {
        $this->services[$id] = $service;
    }

    /** @param callable():ResetInterface $factory */
    public function addLazy(string $id, callable $factory): void
    {
        $this->lazyFactories[$id] = $factory;
    }

    public function realizeLazy(string $id): ResetInterface
    {
        if (isset($this->realizedLazy[$id])) {
            return $this->realizedLazy[$id];
        }
        if (!isset($this->lazyFactories[$id])) {
            throw new RuntimeException('Unknown lazy resettable service: ' . $id);
        }
        return $this->realizedLazy[$id] = ($this->lazyFactories[$id])();
    }

    public function lazyRealized(string $id): bool
    {
        return isset($this->realizedLazy[$id]);
    }

    /** @return list<string> reset service identifiers, deduplicated by object */
    public function reset(): array
    {
        if ($this->unsafe) {
            throw new RuntimeException('Worker is already marked unsafe after a previous reset failure');
        }

        $reset = [];
        $seen = [];
        try {
            foreach (array_merge($this->services, $this->realizedLazy) as $id => $service) {
                $objectId = spl_object_id($service);
                if (isset($seen[$objectId])) {
                    continue;
                }
                $seen[$objectId] = true;
                $service->reset();
                $reset[] = $id;
            }
        } catch (Throwable $failure) {
            $this->unsafe = true;
            throw new RuntimeException('Reset failed; worker reuse is unsafe: ' . $failure->getMessage(), 0, $failure);
        }
        return $reset;
    }

    public function unsafe(): bool
    {
        return $this->unsafe;
    }

    /** @return list<string> */
    public function registeredIds(): array
    {
        return array_values(array_unique(array_merge(array_keys($this->services), array_keys($this->lazyFactories))));
    }
}
