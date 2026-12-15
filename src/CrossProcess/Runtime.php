<?php

declare(strict_types=1);

namespace HeavyWorld\CrossProcess;

use RuntimeException;

final class Runtime
{
    /** @param array<string,mixed> $data */
    public function __construct(
        public readonly string $file,
        public array $data,
    ) {}

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new RuntimeException('Cross-process runtime does not exist: ' . $file);
        }
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid cross-process runtime');
        }
        /** @var array<string,mixed> $data */
        return new self($file, $data);
    }

    /** @param array<string,mixed> $data */
    public static function create(string $file, array $data): self
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create runtime directory');
        }
        $runtime = new self($file, $data);
        $runtime->save();
        return $runtime;
    }

    public function save(): void
    {
        $temporary = $this->file . '.tmp';
        file_put_contents(
            $temporary,
            json_encode($this->data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            LOCK_EX,
        );
        rename($temporary, $this->file);
    }

    public function eventsFile(): string
    {
        return substr($this->file, 0, -5) . '.events.ndjson';
    }

    public function lockFile(): string
    {
        return substr($this->file, 0, -5) . '.lock';
    }

}
