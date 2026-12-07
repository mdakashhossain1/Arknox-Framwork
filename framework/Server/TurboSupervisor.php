<?php

declare(strict_types=1);

namespace Arknox\Server;

use Closure;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use React\Socket\TcpConnector;
use RuntimeException;

class TurboSupervisor
{
    /** @var array<int, array{process: resource|null, port: int, started: float}> */
    protected array $workers = [];

    protected bool $stopping = false;

    protected int $nextBackend = 0;

    protected int $controlPort = 0;

    protected ?SocketServer $control = null;

    /**
     * @param  list<string>  $phpArguments
     * @param  Closure(string): void  $output
     */
    public function __construct(
        protected string $entryScript,
        protected string $host,
        protected int $port,
        protected int $workerCount,
        protected int $maxRequests,
        protected array $phpArguments,
        protected Closure $output,
    ) {
    }

    public static function usesSharedPort(int $workerCount): bool
    {
        return $workerCount > 1 && PHP_OS_FAMILY === 'Linux';
    }

    public function start(): void
    {
        $sharedPort = static::usesSharedPort($this->workerCount);
        $proxied = $this->workerCount > 1 && ! $sharedPort;

        $this->control = new SocketServer('127.0.0.1:0');
        $this->controlPort = (int) parse_url((string) $this->control->getAddress(), PHP_URL_PORT);

        for ($index = 0; $index < $this->workerCount; $index++) {
            $this->workers[$index] = ['process' => null, 'port' => $proxied ? $this->freePort() : $this->port, 'started' => 0.0];
            $this->spawn($index, $sharedPort);
        }

        $loop = Loop::get();
        $loop->addPeriodicTimer(0.5, fn () => $this->reapAndRespawn($sharedPort));

        if ($proxied) {
            $this->startBalancer();
        }

        $stop = function (): void {
            $this->stop();
            Loop::get()->stop();
        };
        if (function_exists('pcntl_signal')) {
            $loop->addSignal(SIGINT, $stop);
            $loop->addSignal(SIGTERM, $stop);
        }
        if (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(function () use ($stop): void {
                $stop();
            });
        }
        register_shutdown_function(fn () => $this->stop());

        $loop->run();
    }

    public function stop(): void
    {
        $this->stopping = true;
        foreach ($this->workers as $worker) {
            if (is_resource($worker['process'])) {
                proc_terminate($worker['process']);
                proc_close($worker['process']);
            }
        }
        $this->workers = [];
    }

    protected function spawn(int $index, bool $sharedPort): void
    {
        $worker = &$this->workers[$index];
        $bindHost = $this->workerCount > 1 && ! $sharedPort ? '127.0.0.1' : $this->host;

        $command = [PHP_BINARY, ...$this->phpArguments, $this->entryScript, 'serve:turbo', '--worker',
            "--host={$bindHost}", "--port={$worker['port']}", "--max-requests={$this->maxRequests}", "--control-port={$this->controlPort}"];
        if ($sharedPort) {
            $command[] = '--reuse-port';
        }

        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, null, null, ['bypass_shell' => true]);
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start a turbo worker process.');
        }
        fclose($pipes[0]);

        $worker['process'] = $process;
        $worker['started'] = microtime(true);
    }

    protected function reapAndRespawn(bool $sharedPort): void
    {
        foreach ($this->workers as $index => $worker) {
            if ($this->stopping || ! is_resource($worker['process']) || proc_get_status($worker['process'])['running']) {
                continue;
            }

            proc_close($worker['process']);
            $this->workers[$index]['process'] = null;
            $crashedOnBoot = microtime(true) - $worker['started'] < 2.0;
            if ($crashedOnBoot) {
                ($this->output)("Turbo worker #{$index} exited during boot; restarting in 2 seconds.");
            }

            Loop::get()->addTimer($crashedOnBoot ? 2.0 : 0.0, function () use ($index, $sharedPort): void {
                if (! $this->stopping) {
                    $this->spawn($index, $sharedPort);
                }
            });
        }
    }

    protected function startBalancer(): void
    {
        $server = new SocketServer("{$this->host}:{$this->port}", ['tcp' => ['backlog' => 1024, 'so_reuseaddr' => true]]);
        $connector = new TcpConnector();

        $server->on('connection', function (ConnectionInterface $client) use ($connector): void {
            $client->pause();
            $this->connectUpstream($connector, $client, 50);
        });
    }

    protected function connectUpstream(TcpConnector $connector, ConnectionInterface $client, int $attemptsLeft): void
    {
        $port = $this->workers[$this->nextBackend++ % $this->workerCount]['port'];

        $connector->connect("127.0.0.1:{$port}")->then(
            function (ConnectionInterface $upstream) use ($client): void {
                $client->pipe($upstream);
                $upstream->pipe($client);
                $client->on('close', fn () => $upstream->end());
                $upstream->on('close', fn () => $client->end());
                $client->resume();
            },
            function () use ($connector, $client, $attemptsLeft): void {
                if ($attemptsLeft > 0 && ! $this->stopping) {
                    Loop::get()->addTimer(0.1, fn () => $this->connectUpstream($connector, $client, $attemptsLeft - 1));

                    return;
                }
                $client->end("HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            },
        );
    }

    protected function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new RuntimeException("Unable to reserve a worker port: {$errorMessage}");
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
