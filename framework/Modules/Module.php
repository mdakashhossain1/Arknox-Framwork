<?php

declare(strict_types=1);

namespace Arknox\Modules;

use Arknox\Support\Str;

final class Module
{
    public function __construct(
        public readonly string $name,
        public readonly string $directory,
        public readonly string $namespace,
        public readonly bool $enabled,
    ) {
    }

    /**
     * The key of the module's views, translations and config: Blog is blog::, UserProfile is user-profile::.
     */
    public function alias(): string
    {
        return Str::kebab($this->name);
    }

    public function path(string $path = ''): string
    {
        return $path === '' ? $this->directory : $this->directory . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
    }

    public function provider(): string
    {
        return $this->namespace . '\\Providers\\' . $this->name . 'ServiceProvider';
    }
}
