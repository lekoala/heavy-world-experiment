<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

/**
 * Deliberately small request-owned aggregate used by the isolation probes.
 * Its begin() method intentionally refuses to overwrite an existing identity:
 * this is the defective shape that persistent runtimes expose when the scope
 * is not reset. Correct strategies either reset it or discard the object.
 */
final class RuntimeRequestScope implements ResetInterface
{
    public ?string $user = null;
    public ?string $organization = null;

    /** @var array<string,mixed> */
    private array $cache = [];

    /** @var array<string,bool> */
    private array $permissions = [];

    /** @var list<string> */
    private array $events = [];

    /** @var list<object> */
    private array $temporaryObjects = [];

    public function begin(string $user, string $organization): void
    {
        if ($this->user === null) {
            $this->user = $user;
            $this->organization = $organization;
        }
    }

    public function cacheRemember(string $key, mixed $value): mixed
    {
        if (!array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $value;
        }
        return $this->cache[$key];
    }

    public function can(string $permission, string $organization): bool
    {
        // The deliberately defective cache key omits the organization. This is
        // exactly the cross-organization decision reuse the probe must detect.
        if (!array_key_exists($permission, $this->permissions)) {
            $this->permissions[$permission] = $organization === 'org-a';
        }
        return $this->permissions[$permission];
    }

    public function emit(string $event): void
    {
        $this->events[] = $event;
    }

    public function allocateTemporary(object $object): void
    {
        $this->temporaryObjects[] = $object;
    }

    /** @return array<string,mixed> */
    public function snapshot(): array
    {
        return [
            'user' => $this->user,
            'organization' => $this->organization,
            'cache' => $this->cache,
            'permissions' => $this->permissions,
            'eventCount' => count($this->events),
            'events' => $this->events,
            'temporaryObjects' => count($this->temporaryObjects),
        ];
    }

    public function reset(): void
    {
        $this->user = null;
        $this->organization = null;
        $this->cache = [];
        $this->permissions = [];
        $this->events = [];
        $this->temporaryObjects = [];
    }
}
