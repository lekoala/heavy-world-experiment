<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

final readonly class RuntimeInput
{
    public function __construct(
        public string $workload = 'w0',
        public string $user = 'anonymous',
        public string $organization = 'none',
        public string $sequence = 'x',
        public bool $failAfterWrite = false,
        public bool $resetFailure = false,
        public string $requestId = '',
        public bool $diagnostics = true,
        public bool $stateCounts = true,
    ) {}

    /** @param array<string,mixed> $query */
    public static function fromQuery(array $query): self
    {
        return new self(
            workload: self::stringValue($query, 'workload', 'w0'),
            user: self::stringValue($query, 'user', 'anonymous'),
            organization: self::stringValue($query, 'org', 'none'),
            sequence: self::stringValue($query, 'sequence', 'x'),
            failAfterWrite: self::boolValue($query, 'failAfterWrite'),
            resetFailure: self::boolValue($query, 'resetFailure'),
            requestId: self::stringValue($query, 'requestId', ''),
            diagnostics: !self::boolValue($query, 'diagnosticsOff'),
            stateCounts: !self::boolValue($query, 'stateCountsOff'),
        );
    }

    /** @param array<string,mixed> $query */
    private static function stringValue(array $query, string $key, string $default): string
    {
        $value = $query[$key] ?? $default;
        return is_scalar($value) ? (string) $value : $default;
    }

    /** @param array<string,mixed> $query */
    private static function boolValue(array $query, string $key): bool
    {
        $value = $query[$key] ?? false;
        return $value === true || $value === '1' || $value === 1 || $value === 'true';
    }
}
