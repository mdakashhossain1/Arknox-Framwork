<?php

declare(strict_types=1);

namespace Arknox\Modules;

use Arknox\Console\Command;
use Arknox\Contracts\Foundation\Application;
use Arknox\Support\Facades\Route;
use Arknox\Support\ServiceProvider;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ModuleRepository::class, static function (Application $app) {
            $path = rtrim((string) $app['config']->get('modules.path', 'modules'), '/\\');

            return new ModuleRepository(
                preg_match('#^([A-Za-z]:)?[/\\\\]#', $path) ? $path : $app->basePath($path),
                trim((string) $app['config']->get('modules.namespace', 'Modules'), '\\'),
            );
        });

        foreach ($this->app->make(ModuleRepository::class)->enabled() as $module) {
            ModuleClassLoader::add($module);
            $this->registerConfig($module);
            if (class_exists($module->provider())) {
                $this->app->register($module->provider());
            }
        }
    }

    public function boot(): void
    {
        $modules = $this->app->make(ModuleRepository::class)->enabled();

        foreach ($modules as $module) {
            if (is_dir($views = $module->path('resources/views'))) {
                $this->loadViewsFrom($views, $module->alias());
            }
            if (is_dir($lang = $module->path('lang'))) {
                $this->loadTranslationsFrom($lang, $module->alias());
                $this->loadJsonTranslationsFrom($lang);
            }
            if (is_dir($migrations = $module->path('database/migrations'))) {
                $this->loadMigrationsFrom($migrations);
            }
            if ($this->app->runningInConsole()) {
                $this->commands($this->discoverCommands($module));
            }
        }

        if ($this->app->routesAreCached()) {
            return;
        }
        $this->app->booted(static function () use ($modules): void {
            foreach ($modules as $module) {
                if (is_file($web = $module->path('routes/web.php'))) {
                    Route::middleware('web')->group($web);
                }
                if (is_file($api = $module->path('routes/api.php'))) {
                    Route::middleware('api')->prefix('api')->group($api);
                }
            }
        });
    }

    private function registerConfig(Module $module): void
    {
        foreach (glob($module->path('config/*.php')) ?: [] as $file) {
            $name = basename($file, '.php');
            $this->mergeConfigFrom($file, $name === 'config' ? $module->alias() : $module->alias() . '.' . $name);
        }
    }

    /**
     * @return list<class-string<Command>>
     */
    private function discoverCommands(Module $module): array
    {
        if (! is_dir($directory = $module->path('app/Console/Commands'))) {
            return [];
        }

        $commands = [];
        foreach (Finder::create()->files()->name('*.php')->in($directory) as $file) {
            $class = $module->namespace . '\\Console\\Commands\\' . str_replace('/', '\\', substr($file->getRelativePathname(), 0, -4));
            if (class_exists($class) && is_subclass_of($class, Command::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $commands[] = $class;
            }
        }

        return $commands;
    }
}
