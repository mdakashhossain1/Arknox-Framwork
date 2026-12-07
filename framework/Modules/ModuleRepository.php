<?php

declare(strict_types=1);

namespace Arknox\Modules;

use Arknox\Support\Str;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class ModuleRepository
{
    /** @var array<string, Module>|null */
    private ?array $modules = null;

    public function __construct(
        private readonly string $path,
        private readonly string $namespace,
    ) {
    }

    public function path(string $module = ''): string
    {
        return $module === '' ? $this->path : $this->path . DIRECTORY_SEPARATOR . $module;
    }

    public function namespace(): string
    {
        return $this->namespace;
    }

    /**
     * @return array<string, Module>
     */
    public function all(): array
    {
        if ($this->modules !== null) {
            return $this->modules;
        }

        $modules = [];
        foreach (glob($this->path . '/*/module.json') ?: [] as $manifest) {
            $directory = dirname($manifest);
            $name = basename($directory);
            if (! preg_match('/^[A-Z][A-Za-z0-9]*$/', $name)) {
                throw new RuntimeException("The module directory [{$name}] must be a StudlyCase name such as Blog or UserProfile.");
            }
            try {
                $data = json_decode((string) file_get_contents($manifest), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new RuntimeException("The module manifest [{$manifest}] is not valid JSON: {$e->getMessage()}");
            }
            $modules[$name] = new Module($name, $directory, $this->namespace . '\\' . $name, (bool) (is_array($data) ? $data['enabled'] ?? true : true));
        }
        ksort($modules);

        return $this->modules = $modules;
    }

    /**
     * @return array<string, Module>
     */
    public function enabled(): array
    {
        return array_filter($this->all(), static fn (Module $module) => $module->enabled);
    }

    public function find(string $name): ?Module
    {
        $name = Str::studly($name);
        foreach ($this->all() as $key => $module) {
            if (strcasecmp($key, $name) === 0) {
                return $module;
            }
        }

        return null;
    }

    public function refresh(): void
    {
        $this->modules = null;
    }

    public function resolve(string $name): Module
    {
        return $this->find($name) ?? throw new InvalidArgumentException(
            'The module [' . Str::studly($name) . '] does not exist. Create it with: php arknox make:module ' . Str::studly($name)
        );
    }
}
