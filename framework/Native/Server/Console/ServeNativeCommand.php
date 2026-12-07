<?php

declare(strict_types=1);

namespace Arknox\Native\Server\Console;

use Arknox\Console\Command;
use Arknox\Native\Server\ServerBuilder;

class ServeNativeCommand extends Command
{
    protected $signature = 'serve:native
        {--host=127.0.0.1 : The IP address the server should listen on}
        {--port=8000 : The port the server should listen on}
        {--workers=auto : PHP turbo workers for the routes that are not compiled}
        {--no-jit : Do not enable OPcache and the JIT compiler for the PHP workers}';

    protected $description = 'Serve compiled routes natively and every other route from PHP turbo workers';

    protected $hidden = true;

    /** @var array<int, resource> */
    private array $processes = [];

    public function handle(): int
    {
        $binary = ServerBuilder::binary($this->arknox);
        if (! is_file($binary)) {
            $this->components->error('The native server has not been built. Run: php arknox build:server');

            return self::FAILURE;
        }
        if (strtolower((string) config('app.cipher')) !== 'aes-256-cbc') {
            $this->components->error('The native server supports the AES-256-CBC cipher only.');

            return self::FAILURE;
        }

        $phpPort = $this->freePort();
        $configPath = ServerBuilder::directory($this->arknox) . DIRECTORY_SEPARATOR . 'config.json';
        file_put_contents($configPath, json_encode($this->runtimeConfig($phpPort), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $php = array_filter([
            PHP_BINARY, $this->arknox->basePath('arknox'), 'serve:turbo', '--host=127.0.0.1', "--port={$phpPort}",
            '--workers=' . $this->option('workers'), $this->option('no-jit') ? '--no-jit' : null,
        ]);

        $this->processes[] = $this->start($php, true);
        $this->processes[] = $this->start([$binary, $configPath], false);

        register_shutdown_function($this->stop(...));
        if (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(fn () => $this->stop());
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, fn () => exit(0));
            pcntl_signal(SIGTERM, fn () => exit(0));
        }

        while (true) {
            foreach ($this->processes as $process) {
                if (! proc_get_status($process)['running']) {
                    $this->stop();

                    return self::FAILURE;
                }
            }
            usleep(250_000);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runtimeConfig(int $phpPort): array
    {
        $headers = (array) config('security.headers', []);
        $enabled = $headers['enabled'] ?? true;
        unset($headers['enabled']);

        $database = config('database.default') === 'sqlite' ? realpath((string) config('database.connections.sqlite.database')) : false;
        $session = (array) config('session');

        return [
            'host' => $this->option('host'),
            'port' => (int) $this->option('port'),
            'upstream' => "127.0.0.1:{$phpPort}",
            'key' => config('app.key'),
            'previous_keys' => array_values(array_filter((array) config('app.previous_keys', []))),
            'database' => $database ?: null,
            'synchronous' => config('database.connections.sqlite.synchronous'),
            'busy_timeout' => (int) (config('database.connections.sqlite.busy_timeout') ?? 5000),
            'headers' => $enabled ? array_values(array_map(
                fn ($name, $value) => [$name, (string) $value],
                array_keys($headers = array_filter($headers, fn ($value) => $value !== null && $value !== '')),
                $headers,
            )) : [],
            'hsts' => null,
            'cors' => ServerBuilder::corsHeaders() ?? [],
            'debug' => (bool) config('app.debug'),
            'down_file' => $this->arknox->storagePath('framework/down'),
            'session' => [
                'driver' => $session['driver'] ?? 'database',
                'cookie' => $session['cookie'] ?? 'arknox-session',
                'lifetime' => (int) ($session['lifetime'] ?? 120),
                'expire_on_close' => (bool) ($session['expire_on_close'] ?? false),
                'path' => $session['path'] ?? '/',
                'domain' => $session['domain'] ?? null,
                'secure' => $session['secure'] ?? null,
                'http_only' => (bool) ($session['http_only'] ?? true),
                'same_site' => $session['same_site'] ?? null,
                'partitioned' => (bool) ($session['partitioned'] ?? false),
                'lottery' => $session['lottery'] ?? [2, 100],
                'table' => $session['table'] ?? 'sessions',
            ],
        ];
    }

    /**
     * @param array<int, string> $command
     * @return resource
     */
    private function start(array $command, bool $quiet)
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => $quiet ? ['file', $this->nullDevice(), 'w'] : STDOUT, 2 => STDERR], $pipes, $this->arknox->basePath(), null, ['bypass_shell' => true]);
        if (! is_resource($process)) {
            $this->components->error('Could not start ' . $command[0]);
            exit(1);
        }

        return $process;
    }

    private function stop(): void
    {
        foreach ($this->processes as $process) {
            $status = proc_get_status($process);
            if ($status['running']) {
                if (PHP_OS_FAMILY === 'Windows') {
                    exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL');
                } else {
                    proc_terminate($process);
                }
            }
        }
        $this->processes = [];
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) strrchr((string) $name, ':'), 1);
    }

    private function nullDevice(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }
}
