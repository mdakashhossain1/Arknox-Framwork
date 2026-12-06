<?php

declare(strict_types=1);

namespace Arknox\Server\Console;

use Arknox\Console\Command;
use Arknox\Server\TurboServer;
use Arknox\Support\Env;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'serve:turbo')]
class TurboServeCommand extends Command
{
    protected $signature = 'serve:turbo
        {--host= : The host address to serve the application on}
        {--port= : The port to serve the application on}
        {--max-requests=0 : Stop the worker after this many requests (0 = unlimited)}';

    protected $description = 'Serve the application from a persistent in-memory worker (no bootstrap per request)';

    public function handle(): int
    {
        $host = (string) ($this->option('host') ?: Env::get('ARKNOX_SERVER_HOST', '127.0.0.1'));
        $port = (int) ($this->option('port') ?: Env::get('ARKNOX_SERVER_PORT', 8000));

        $this->components->info("Arknox turbo server running on [http://{$host}:{$port}].");
        $this->comment('  <fg=yellow;options=bold>Press Ctrl+C to stop the server</>');
        $this->newLine();

        (new TurboServer($this->arknox, $host, $port, (int) $this->option('max-requests')))->start();

        return self::SUCCESS;
    }
}
