<?php

declare(strict_types=1);

namespace Arknox\Server\Console;

use Arknox\Console\Command;
use Arknox\Server\TurboServer;
use Arknox\Server\TurboSupervisor;
use Arknox\Support\Env;
use React\Socket\ConnectionInterface;
use React\Socket\TcpConnector;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'serve:turbo')]
class TurboServeCommand extends Command
{
    protected $signature = 'serve:turbo
        {--host= : The host address to serve the application on}
        {--port= : The port to serve the application on}
        {--workers=1 : Number of worker processes, or "auto" for one per CPU core}
        {--max-requests=0 : Restart a worker after this many requests (0 = unlimited)}
        {--no-jit : Do not enable OPcache and the JIT compiler for the workers}
        {--worker : Internal: run as a single worker under the supervisor}
        {--reuse-port : Internal: bind with SO_REUSEPORT so several workers share the port}
        {--control-port= : Internal: supervisor port; the worker exits when that connection closes}';

    protected $description = 'Serve the application from persistent in-memory workers (no bootstrap per request)';

    protected $hidden = true;

    public function handle(): int
    {
        $host = (string) ($this->option('host') ?: Env::get('ARKNOX_SERVER_HOST', '127.0.0.1'));
        $port = (int) ($this->option('port') ?: Env::get('ARKNOX_SERVER_PORT', 8000));
        $maxRequests = (int) $this->option('max-requests');

        if ($this->option('worker')) {
            if ($controlPort = (int) $this->option('control-port')) {
                $this->exitWhenSupervisorStops($controlPort);
            }
            (new TurboServer($this->arknox, $host, $port, $maxRequests, (bool) $this->option('reuse-port')))->start();

            return self::SUCCESS;
        }

        $workers = $this->workerCount();
        $jitArguments = $this->option('no-jit') || $this->jitIsActive() ? [] : $this->jitArguments();
        $jitOn = ! $this->option('no-jit') && ($this->jitIsActive() || $jitArguments !== []);

        $this->components->info(sprintf(
            'Arknox turbo server running on [http://%s:%d] with %d %s, JIT %s.',
            $host, $port, $workers, $workers === 1 ? 'worker' : 'workers', $jitOn ? 'on' : 'off',
        ));
        $this->comment('  <fg=yellow;options=bold>Press Ctrl+C to stop the server</>');
        $this->newLine();

        if ($workers === 1 && $jitArguments === []) {
            (new TurboServer($this->arknox, $host, $port, $maxRequests))->start();

            return self::SUCCESS;
        }

        (new TurboSupervisor(
            $this->arknox->basePath('arknox'), $host, $port, $workers, $maxRequests, $jitArguments,
            fn (string $message) => $this->components->warn($message),
        ))->start();

        return self::SUCCESS;
    }

    protected function exitWhenSupervisorStops(int $controlPort): void
    {
        (new TcpConnector())->connect("127.0.0.1:{$controlPort}")->then(
            fn (ConnectionInterface $connection) => $connection->on('close', fn () => exit(0)),
            fn () => exit(1),
        );
    }

    protected function workerCount(): int
    {
        $option = (string) $this->option('workers');

        return max(1, $option === 'auto' ? $this->cpuCount() : (int) $option);
    }

    protected function cpuCount(): int
    {
        $count = match (PHP_OS_FAMILY) {
            'Windows' => (int) getenv('NUMBER_OF_PROCESSORS'),
            'Darwin', 'BSD' => (int) shell_exec('sysctl -n hw.ncpu'),
            default => is_readable('/proc/cpuinfo') ? preg_match_all('/^processor\s*:/m', (string) file_get_contents('/proc/cpuinfo')) : 0,
        };

        return max(1, $count);
    }

    protected function jitIsActive(): bool
    {
        return function_exists('opcache_get_status') && (bool) (opcache_get_status(false)['jit']['on'] ?? false);
    }

    /**
     * @return list<string>
     */
    protected function jitArguments(): array
    {
        $arguments = extension_loaded('Zend OPcache') ? [] : ['-d', 'zend_extension=opcache'];
        array_push($arguments, '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=128M');

        $probe = proc_open(
            [PHP_BINARY, ...$arguments, '-r', 'echo (int) (function_exists("opcache_get_status") && (opcache_get_status(false)["jit"]["on"] ?? false));'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true],
        );
        if (! is_resource($probe)) {
            return [];
        }
        $result = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($probe);

        return $result === '1' ? $arguments : [];
    }
}
