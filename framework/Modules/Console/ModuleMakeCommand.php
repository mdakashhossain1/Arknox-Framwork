<?php

declare(strict_types=1);

namespace Arknox\Modules\Console;

use Arknox\Console\Command;
use Arknox\Filesystem\Filesystem;
use Arknox\Modules\Module;
use Arknox\Modules\ModuleRepository;
use Arknox\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'make:module')]
class ModuleMakeCommand extends Command
{
    protected $signature = 'make:module {name : The module name, such as Blog}';

    protected $description = 'Create a new module (routes, views, config, migrations and tests in one folder)';

    private const FILES = [
        'module.json' => 'module.json.stub',
        'app/Providers/{{ name }}ServiceProvider.php' => 'provider.stub',
        'app/Http/Controllers/{{ name }}Controller.php' => 'controller.stub',
        'routes/web.php' => 'web.stub',
        'routes/api.php' => 'api.stub',
        'resources/views/index.blade.php' => 'view.stub',
        'config/config.php' => 'config.stub',
        'tests/Feature/{{ name }}Test.php' => 'test.stub',
        'app/Models/.gitkeep' => null,
        'database/migrations/.gitkeep' => null,
        'database/factories/.gitkeep' => null,
        'database/seeders/.gitkeep' => null,
    ];

    public function handle(Filesystem $files, ModuleRepository $modules): int
    {
        $name = Str::studly(trim((string) $this->argument('name')));
        if (! preg_match('/^[A-Z][A-Za-z0-9]*$/', $name)) {
            $this->components->error('The module name must contain only letters and digits, such as Blog or UserProfile.');

            return self::FAILURE;
        }
        if ($files->exists($directory = $modules->path($name))) {
            $this->components->error("The module [{$name}] already exists.");

            return self::FAILURE;
        }

        $module = new Module($name, $directory, $modules->namespace() . '\\' . $name, true);
        $replace = ['{{ name }}' => $module->name, '{{ alias }}' => $module->alias(), '{{ namespace }}' => $module->namespace];

        foreach (self::FILES as $target => $stub) {
            $path = $module->path(strtr($target, $replace));
            $files->ensureDirectoryExists(dirname($path));
            $files->put($path, $stub === null ? '' : strtr($files->get(__DIR__ . '/../stubs/' . $stub), $replace));
        }
        $modules->refresh();

        $this->components->info("Module [{$name}] created in " . str_replace($this->arknox->basePath() . DIRECTORY_SEPARATOR, '', $directory) . '.');
        $this->components->twoColumnDetail('Page', url($module->alias()));
        $this->components->twoColumnDetail('API', url('api/' . $module->alias()));
        $this->components->twoColumnDetail('Add classes', "php arknox make:model Post --module={$name}");

        return self::SUCCESS;
    }
}
