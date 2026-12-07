<?php

declare(strict_types=1);

namespace Arknox\Modules;

/**
 * PSR-4 loading for module classes, so modules need no composer.json change or dump-autoload.
 * The map is process-wide on purpose: it only grows at boot and holds no request data.
 */
final class ModuleClassLoader
{
    /** @var array<string, string> namespace prefix => directory, longest prefix first */
    private static array $prefixes = [];

    /** @var array<string, true> */
    private static array $modules = [];

    private static bool $registered = false;

    public static function add(Module $module): void
    {
        self::$modules[$module->namespace] = true;
        self::$prefixes[$module->namespace . '\\Database\\Factories\\'] = $module->path('database/factories');
        self::$prefixes[$module->namespace . '\\Database\\Seeders\\'] = $module->path('database/seeders');
        self::$prefixes[$module->namespace . '\\Tests\\'] = $module->path('tests');
        self::$prefixes[$module->namespace . '\\'] = $module->path('app');
        uksort(self::$prefixes, static fn (string $a, string $b) => strlen($b) <=> strlen($a));

        if (! self::$registered) {
            spl_autoload_register(self::load(...));
            self::$registered = true;
        }
    }

    public static function load(string $class): void
    {
        foreach (self::$prefixes as $prefix => $directory) {
            if (str_starts_with($class, $prefix)) {
                $file = $directory . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;

                    return;
                }
            }
        }
    }

    /**
     * The namespace of the loaded module a class belongs to, such as Modules\Blog.
     */
    public static function moduleOf(string $class): ?string
    {
        foreach (array_keys(self::$modules) as $namespace) {
            if (str_starts_with($class, $namespace . '\\')) {
                return $namespace;
            }
        }

        return null;
    }
}
