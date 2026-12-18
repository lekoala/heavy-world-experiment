<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

final readonly class RuntimeConfig
{
    public function __construct(
        public string $strategy,
        public string $dsn,
        public string $user,
        public string $password,
        public string $schema,
        public bool $persistentPdo = false,
    ) {}

    public static function fromEnvironment(): self
    {
        return new self(
            strategy: strtolower(getenv('RUNTIME_SHIFT_STRATEGY') ?: 's3'),
            dsn: getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test',
            user: getenv('HEAVY_WORLD_USER') ?: 'heavy',
            password: getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy',
            schema: getenv('RUNTIME_SHIFT_SCHEMA') ?: 'runtime_shift',
            persistentPdo: in_array(strtolower(getenv('RUNTIME_SHIFT_PERSISTENT_PDO') ?: '0'), ['1', 'true', 'yes'], true),
        );
    }

    /** @return array{strategy:string,dsn:string,user:string,password:string,schema:string,persistentPdo:bool} */
    public function export(): array
    {
        return [
            'strategy' => $this->strategy,
            'dsn' => $this->dsn,
            'user' => $this->user,
            'password' => $this->password,
            'schema' => $this->schema,
            'persistentPdo' => $this->persistentPdo,
        ];
    }
}
