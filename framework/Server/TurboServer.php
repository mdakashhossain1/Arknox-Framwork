<?php

declare(strict_types=1);

namespace Arknox\Server;

use Arknox\Contracts\Debug\ExceptionHandler;
use Arknox\Contracts\Http\Kernel;
use Arknox\Foundation\Application;
use Arknox\Http\Request;
use Arknox\Support\Facades\Facade;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class TurboServer
{
    private const MIME_TYPES = [
        'css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript', 'json' => 'application/json',
        'map' => 'application/json', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
        'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        'txt' => 'text/plain', 'xml' => 'application/xml', 'html' => 'text/html', 'wasm' => 'application/wasm',
    ];

    protected Kernel $kernel;

    protected int $requestsHandled = 0;

    protected string $date;

    protected float $startedAt;

    protected ?array $usageAtStart;

    public function __construct(
        protected Application $app,
        protected string $host = '127.0.0.1',
        protected int $port = 8000,
        protected int $maxRequests = 0,
        protected bool $reusePort = false,
    ) {
        $this->kernel = $app->make(Kernel::class);
        $this->date = gmdate('D, d M Y H:i:s').' GMT';
        $this->startedAt = hrtime(true) / 1e6;
        $this->usageAtStart = function_exists('getrusage') ? getrusage() : null;
    }

    public function start(): void
    {
        $loop = Loop::get();
        $loop->addPeriodicTimer(1.0, fn () => $this->date = gmdate('D, d M Y H:i:s').' GMT');

        $socket = new SocketServer("{$this->host}:{$this->port}", [
            'tcp' => ['backlog' => 1024, 'so_reuseaddr' => true, 'so_reuseport' => $this->reusePort],
        ], $loop);

        $socket->on('connection', function (ConnectionInterface $connection): void {
            $buffer = '';
            $connection->on('data', function (string $chunk) use ($connection, &$buffer): void {
                $buffer .= $chunk;
                while (($headerEnd = strpos($buffer, "\r\n\r\n")) !== false) {
                    $parsed = $this->parse(substr($buffer, 0, $headerEnd));
                    if ($parsed === null) {
                        $connection->end("HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");

                        return;
                    }

                    $length = (int) ($parsed['headers']['content-length'] ?? 0);
                    if (strlen($buffer) < $headerEnd + 4 + $length) {
                        return;
                    }
                    $body = substr($buffer, $headerEnd + 4, $length);
                    $buffer = (string) substr($buffer, $headerEnd + 4 + $length);

                    $connectionHeader = strtolower($parsed['headers']['connection'] ?? '');
                    $keepAlive = $parsed['protocol'] === 'HTTP/1.0'
                        ? $connectionHeader === 'keep-alive'
                        : $connectionHeader !== 'close';
                    $wire = $this->respond($parsed, $body, $connection->getRemoteAddress(), $keepAlive);

                    if (! $keepAlive) {
                        $connection->end($wire);

                        return;
                    }
                    $connection->write($wire);

                    if ($this->maxRequests > 0 && $this->requestsHandled >= $this->maxRequests) {
                        Loop::get()->stop();
                    }
                }
            });
        });

        $loop->run();
    }

    public function metrics(): array
    {
        $wallMs = max(0.001, hrtime(true) / 1e6 - $this->startedAt);
        $cpuMs = 0.0;
        $usage = function_exists('getrusage') ? getrusage() : null;
        if ($usage !== null && $this->usageAtStart !== null) {
            foreach (['ru_utime', 'ru_stime'] as $kind) {
                $cpuMs += ($usage["{$kind}.tv_sec"] - $this->usageAtStart["{$kind}.tv_sec"]) * 1000
                    + ($usage["{$kind}.tv_usec"] - $this->usageAtStart["{$kind}.tv_usec"]) / 1000;
            }
        }

        return [
            'requests_handled' => $this->requestsHandled,
            'uptime_ms' => round($wallMs, 2),
            'cpu_total_ms' => round($cpuMs, 2),
            'cpu_usage_pct' => round(min(100.0, $cpuMs / $wallMs * 100), 2),
            'memory_current_mb' => round(memory_get_usage(true) / 1048576, 2),
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
        ];
    }

    /**
     * @return array{method: string, target: string, protocol: string, headers: array<string, string>}|null
     */
    protected function parse(string $head): ?array
    {
        $lines = explode("\r\n", $head);
        $parts = explode(' ', array_shift($lines), 3);
        if (count($parts) < 2) {
            return null;
        }

        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
            }
        }

        return ['method' => strtoupper($parts[0]), 'target' => $parts[1], 'protocol' => $parts[2] ?? 'HTTP/1.1', 'headers' => $headers];
    }

    protected function respond(array $parsed, string $body, ?string $remote, bool $keepAlive): string
    {
        $this->requestsHandled++;
        $path = rawurldecode(strtok($parsed['target'], '?') ?: '/');

        if ($path === '/__arknox_metrics' && $this->app->hasDebugModeEnabled()) {
            return $this->wire(200, ['Content-Type' => ['application/json']], (string) json_encode($this->metrics()), $keepAlive);
        }

        if (($static = $this->staticFile($path)) !== null) {
            return $this->wire(200, [
                'Content-Type' => [self::MIME_TYPES[strtolower(pathinfo($static, PATHINFO_EXTENSION))] ?? 'application/octet-stream'],
                'Cache-Control' => ['public, max-age=3600'],
            ], (string) file_get_contents($static), $keepAlive);
        }

        $request = $this->makeRequest($parsed, $body, $remote);

        try {
            $response = $this->kernel->handle($request);
            [$status, $headers, $content] = $this->flatten($response);
            $this->kernel->terminate($request, $response);
        } catch (Throwable $e) {
            $this->app->make(ExceptionHandler::class)->report($e);
            [$status, $headers, $content] = [500, ['Content-Type' => ['text/plain']], 'Internal Server Error'];
        } finally {
            $this->flushState();
        }

        return $this->wire($status, $headers, $content, $keepAlive);
    }

    protected function makeRequest(array $parsed, string $body, ?string $remote): Request
    {
        $server = [
            'SERVER_SOFTWARE' => 'Arknox Turbo',
            'SERVER_NAME' => $this->host,
            'SERVER_PORT' => $this->port,
            'SERVER_PROTOCOL' => $parsed['protocol'],
            'REMOTE_ADDR' => $remote !== null ? (string) parse_url($remote, PHP_URL_HOST) : '127.0.0.1',
            'REQUEST_TIME' => time(),
            'REQUEST_TIME_FLOAT' => microtime(true),
        ];
        foreach ($parsed['headers'] as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : "HTTP_{$key}"] = $value;
        }

        $cookies = [];
        foreach (explode(';', $parsed['headers']['cookie'] ?? '') as $pair) {
            if (str_contains($pair, '=')) {
                [$name, $value] = explode('=', trim($pair), 2);
                $cookies[$name] = urldecode($value);
            }
        }

        $parameters = [];
        if (str_starts_with($parsed['headers']['content-type'] ?? '', 'application/x-www-form-urlencoded')) {
            parse_str($body, $parameters);
        }

        return Request::create($parsed['target'], $parsed['method'], $parameters, $cookies, [], $server, $body);
    }

    protected function staticFile(string $path): ?string
    {
        if ($path === '/' || str_contains($path, '..') || str_ends_with($path, '.php')) {
            return null;
        }
        $file = $this->app->publicPath(ltrim($path, '/'));

        return is_file($file) ? $file : null;
    }

    /**
     * @return array{int, array<string, list<string>>, string}
     */
    protected function flatten(Response $response): array
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            ob_start();
            $response->sendContent();
            $content = (string) ob_get_clean();
        } else {
            $content = (string) $response->getContent();
        }

        $headers = $response->headers->allPreserveCaseWithoutCookies();
        foreach ($response->headers->getCookies() as $cookie) {
            $headers['Set-Cookie'][] = (string) $cookie;
        }

        return [$response->getStatusCode(), $headers, $content];
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    protected function wire(int $status, array $headers, string $content, bool $keepAlive): string
    {
        $wire = "HTTP/1.1 {$status} ".(Response::$statusTexts[$status] ?? '')."\r\n";
        unset($headers['Content-Length'], $headers['content-length'], $headers['Connection'], $headers['Date'], $headers['date']);
        foreach ($headers as $name => $values) {
            foreach ((array) $values as $value) {
                $wire .= "{$name}: {$value}\r\n";
            }
        }

        return $wire.'Date: '.$this->date."\r\nContent-Length: ".strlen($content)
            ."\r\nConnection: ".($keepAlive ? 'keep-alive' : 'close')."\r\n\r\n".$content;
    }

    protected function flushState(): void
    {
        $app = $this->app;

        if ($app->resolved('auth')) {
            $app['auth']->forgetGuards();
        }
        if ($app->resolved('session')) {
            $app['session']->forgetDrivers();
        }
        $app->forgetInstance('session.store');
        if ($app->resolved('cookie')) {
            $app['cookie']->flushQueuedCookies();
        }
        if ($app->resolved('translator')) {
            $app['translator']->setLocale($app['config']->get('app.locale'));
        }
        if ($app->resolved('db')) {
            foreach ($app['db']->getConnections() as $connection) {
                $connection->flushQueryLog();
                $connection->forgetRecordModificationState();
            }
        }
        if ($app->resolved('log')) {
            $app['log']->withoutContext();
        }

        $app->forgetScopedInstances();
        Facade::clearResolvedInstance('session');
        Facade::clearResolvedInstance('auth');

        if ($this->requestsHandled % 1000 === 0) {
            gc_collect_cycles();
        }
    }
}
