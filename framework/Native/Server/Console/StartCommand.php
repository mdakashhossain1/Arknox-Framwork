<?php

declare(strict_types=1);

namespace Arknox\Native\Server\Console;

use Arknox\Console\Command;
use Arknox\Native\Server\ServerBuilder;
use RuntimeException;

class StartCommand extends Command
{
    protected $signature = 'start
        {--host=127.0.0.1 : The IP address the server should listen on}
        {--port=8000 : The port the server should listen on}
        {--workers=auto : PHP worker processes, or auto for one per CPU core}
        {--php : Serve every route from PHP workers, without the native server}
        {--check : List which routes run natively and which run on PHP, then exit}';

    protected $description = 'Start the fastest server this machine supports: native routes plus PHP workers, or PHP workers alone';

    public function handle(): int
    {
        $builder = new ServerBuilder($this->arknox);

        if ($this->option('php')) {
            return $this->turbo();
        }

        $result = $builder->compile();

        if ($this->option('check')) {
            $this->report($result);

            return self::SUCCESS;
        }

        if ($result['native'] === []) {
            $this->components->info('No route can run natively yet; starting PHP workers. Run php arknox start --check to see why.');

            return $this->turbo();
        }
        if (strtolower((string) config('app.cipher')) !== 'aes-256-cbc') {
            $this->components->warn('The native server needs the AES-256-CBC cipher; starting PHP workers.');

            return $this->turbo();
        }

        if (! $builder->isBuilt($result['source'])) {
            if (! $builder->canBuild()) {
                $this->components->warn('Rust is not installed, so routes cannot be compiled natively (https://rustup.rs). Starting PHP workers.');

                return $this->turbo();
            }

            $builder->generate();
            $built = $this->components->task('Compiling ' . count($result['native']) . ' route(s) to native code', function () use ($builder) {
                try {
                    $builder->build(fn () => null);
                } catch (RuntimeException $e) {
                    $this->newLine();
                    $this->components->error($e->getMessage());

                    return false;
                }

                return true;
            });

            if (! $built) {
                $this->components->warn('Starting PHP workers instead.');

                return $this->turbo();
            }
        }

        $this->components->info(count($result['native']) . ' route(s) run natively, ' . count($result['php']) . ' on PHP workers.');

        return $this->call('serve:native', $this->serverOptions());
    }

    /**
     * @param array{native: list<string>, php: array<string, string>, source: string} $result
     */
    private function report(array $result): void
    {
        $this->components->info(count($result['native']) . ' route(s) run natively, ' . count($result['php']) . ' on PHP workers.');
        foreach ($result['native'] as $route) {
            $this->components->twoColumnDetail($route, '<fg=green>native</>');
        }
        foreach ($result['php'] as $route => $reason) {
            $this->components->twoColumnDetail($route, "<fg=gray>PHP: {$reason}</>");
        }
    }

    private function turbo(): int
    {
        return $this->call('serve:turbo', $this->serverOptions());
    }

    /**
     * @return array<string, string>
     */
    private function serverOptions(): array
    {
        return [
            '--host' => (string) $this->option('host'),
            '--port' => (string) $this->option('port'),
            '--workers' => (string) $this->option('workers'),
        ];
    }
}
