<?php

declare(strict_types=1);

namespace Arknox\Native\Server\Console;

use Arknox\Console\Command;
use Arknox\Native\Server\ServerBuilder;
use RuntimeException;

class BuildServerCommand extends Command
{
    protected $signature = 'build:server
        {--dry-run : Show which routes compile to native code without building}';

    protected $description = 'Compile routes to a native server binary for php arknox serve --native';

    protected $hidden = true;

    public function handle(): int
    {
        $builder = new ServerBuilder($this->arknox);
        $result = $builder->generate();

        $this->components->info(count($result['native']) . ' route(s) compiled to native code, ' . count($result['php']) . ' served by PHP.');
        foreach ($result['native'] as $route) {
            $this->components->twoColumnDetail($route, '<fg=green>native</>');
        }
        foreach ($result['php'] as $route => $reason) {
            $this->components->twoColumnDetail($route, "<fg=gray>PHP: {$reason}</>");
        }

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->task('Building the native server with cargo (release, LTO)', function () use ($builder, &$binary) {
            try {
                $builder->build(function (string $path) use (&$binary) {
                    $binary = $path;
                });
            } catch (RuntimeException $e) {
                $this->newLine();
                $this->components->error($e->getMessage());

                return false;
            }

            return true;
        });

        if (! isset($binary)) {
            return self::FAILURE;
        }

        $this->components->info("Built {$binary}. Start it with: php arknox serve --native");

        return self::SUCCESS;
    }
}
