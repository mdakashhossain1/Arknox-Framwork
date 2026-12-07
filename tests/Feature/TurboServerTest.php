<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

class TurboServerTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    protected function tearDown(): void
    {
        if (! is_resource($this->process)) {
            return;
        }

        $pid = proc_get_status($this->process)['pid'];
        if (PHP_OS_FAMILY === 'Windows') {
            exec("taskkill /F /T /PID {$pid} 2>NUL");
        } else {
            proc_terminate($this->process);
        }
        proc_close($this->process);
    }

    public function test_multiple_workers_serve_requests_with_security_headers(): void
    {
        $port = $this->freePort();
        $this->process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2).'/arknox', 'serve:turbo', "--port={$port}", '--workers=2', '--no-jit'],
            [0 => ['pipe', 'r'], 1 => ['file', $this->nullDevice(), 'w'], 2 => ['file', $this->nullDevice(), 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['APP_ENV' => 'testing', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array'] + getenv(),
            ['bypass_shell' => true],
        );

        $responses = [];
        $deadline = microtime(true) + 30;
        while (count($responses) < 6 && microtime(true) < $deadline) {
            $response = $this->get($port, count($responses) % 2 === 0 ? '/' : '/up');
            if ($response === null) {
                usleep(250_000);

                continue;
            }
            $responses[] = $response;
        }

        $this->assertCount(6, $responses, 'The turbo server did not answer within 30 seconds.');
        foreach ($responses as $response) {
            $this->assertStringStartsWith('HTTP/1.1 200', $response);
        }
        $this->assertMatchesRegularExpression('/^X-Frame-Options: /mi', $responses[0]);
    }

    private function get(int $port, string $path): ?string
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errorCode, $errorMessage, 1);
        if ($socket === false) {
            return null;
        }
        stream_set_timeout($socket, 10);
        fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        $response = (string) stream_get_contents($socket);
        fclose($socket);

        return $response === '' ? null : $response;
    }

    private function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);

        return $port;
    }

    private function nullDevice(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }
}
