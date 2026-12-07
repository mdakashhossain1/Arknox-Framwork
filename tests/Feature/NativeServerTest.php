<?php

namespace Tests\Feature;

use App\Http\Controllers\Controller;
use App\Models\User;
use Arknox\Foundation\Http\FormRequest;
use Arknox\Foundation\Testing\RefreshDatabase;
use Arknox\Native\Server\ServerBuilder;
use Arknox\Support\Facades\Route;
use Arknox\Support\Facades\View;
use Tests\TestCase;

class NativeServerTest extends TestCase
{
    use RefreshDatabase;

    /** @var resource|null */
    private $process = null;

    protected function setUp(): void
    {
        parent::setUp();

        View::addLocation(dirname(__DIR__) . '/fixtures/views');

        Route::middleware('web')->group(function () {
            Route::get('/native/json', fn () => ['hello' => 'world', 'path' => 'a/b', 'n' => 42]);
            Route::get('/native/users', fn () => ['count' => User::count(), 'users' => User::orderBy('id')->limit(2)->get(['id', 'name'])]);
            Route::view('/native/view', 'native-list', ['items' => range(1, 5), 'title' => 'Tom <3']);
            Route::get('/native/users/{id}', fn ($id) => ['id' => $id]);
            Route::post('/native/form', fn () => 'saved');
        });
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            $pid = proc_get_status($this->process)['pid'];
            PHP_OS_FAMILY === 'Windows' ? exec("taskkill /F /T /PID {$pid} 2>NUL") : proc_terminate($this->process);
            proc_close($this->process);
        }

        parent::tearDown();
    }

    public function test_supported_routes_compile_and_the_rest_stay_on_php(): void
    {
        $result = (new ServerBuilder($this->app))->compile();

        $this->assertContains('GET|HEAD /native/json', $result['native']);
        $this->assertContains('GET|HEAD /native/users', $result['native']);
        $this->assertContains('GET|HEAD /native/view', $result['native']);
        $this->assertContains('GET|HEAD /native/users/{id}', $result['native']);
        $this->assertSame('web routes other than GET are not compiled yet', $result['php']['POST /native/form']);

        $this->assertStringContainsString('Reply::json_static(b"{\"hello\":\"world\",\"path\":\"a\\\\/b\",\"n\":42}")', $result['source']);
        $this->assertStringContainsString('select count(*) as aggregate from \"users\"', $result['source']);
        $this->assertStringContainsString('select \"id\", \"name\" from \"users\" order by \"id\" asc limit 2', $result['source']);
        $this->assertStringContainsString('("password", Cast::Hidden)', $result['source']);
        $this->assertStringContainsString('out.raw(ctx.csrf_token());', $result['source']);
    }

    public function test_controllers_form_requests_and_route_model_binding_compile(): void
    {
        Route::middleware('api')->prefix('api')->group(function () {
            Route::put('/native/users/{user}', [NativeUserController::class, 'update']);
            Route::delete('/native/users/{user}', [NativeUserController::class, 'destroy']);
        });

        $result = (new ServerBuilder($this->app))->compile();

        $this->assertContains('PUT /api/native/users/{user}', $result['native']);
        $this->assertContains('DELETE /api/native/users/{user}', $result['native']);
        $this->assertStringContainsString('select * from \"users\" where \"id\" = ? limit 1', $result['source']);
        $this->assertStringContainsString('ctx.model_missing("No query results for model [App', $result['source']);
        $this->assertStringContainsString('"The name field is required."', $result['source']);
        $this->assertStringContainsString('db::update_plan(', $result['source']);
        $this->assertStringContainsString('delete from \"users\" where \"id\" = ?', $result['source']);
    }

    public function test_the_native_binary_returns_the_same_bytes_as_php(): void
    {
        if (getenv('ARKNOX_NATIVE_TESTS') !== '1') {
            $this->markTestSkipped('Set ARKNOX_NATIVE_TESTS=1 to build and run the native server (needs Rust).');
        }

        $builder = new ServerBuilder($this->app);
        $builder->generate();
        $builder->build(fn () => null);

        $port = $this->freePort();
        $config = ServerBuilder::directory($this->app) . '/test-config.json';
        file_put_contents($config, json_encode([
            'host' => '127.0.0.1',
            'port' => $port,
            'key' => config('app.key'),
            'headers' => [['X-Frame-Options', 'SAMEORIGIN']],
            'session' => ['driver' => 'cookie', 'cookie' => config('session.cookie'), 'lifetime' => 120, 'same_site' => 'lax'],
        ]));

        $this->process = proc_open(
            [ServerBuilder::binary($this->app), $config],
            [0 => ['pipe', 'r'], 1 => ['file', $this->nullDevice(), 'w'], 2 => ['file', $this->nullDevice(), 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );

        foreach (['/native/json', '/native/view'] as $path) {
            $native = $this->fetch($port, $path);
            $this->assertNotNull($native, "The native server did not answer {$path}.");
            [$head, $body] = explode("\r\n\r\n", $native, 2);

            $php = $this->get($path);
            $php->assertOk();

            $this->assertSame($this->withoutCsrfValue((string) $php->getContent()), $this->withoutCsrfValue($body), "Body of {$path} differs from PHP.");
            $this->assertMatchesRegularExpression('/^set-cookie: XSRF-TOKEN=/mi', $head);
            $this->assertMatchesRegularExpression('/^x-frame-options: SAMEORIGIN/mi', $head);
        }
    }

    private function withoutCsrfValue(string $html): string
    {
        return (string) preg_replace('/name="_token" value="[A-Za-z0-9]{40}"/', 'name="_token" value=""', $html);
    }

    private function fetch(int $port, string $path): ?string
    {
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errorCode, $errorMessage, 1);
            if ($socket === false) {
                usleep(200_000);

                continue;
            }
            stream_set_timeout($socket, 10);
            fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $response = (string) stream_get_contents($socket);
            fclose($socket);

            return $response === '' ? null : $response;
        }

        return null;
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

final class NativeUserRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required|string|max:100'];
    }
}

final class NativeUserController extends Controller
{
    public function update(NativeUserRequest $request, User $user)
    {
        $user->update($request->validated());

        return $user;
    }

    public function destroy(User $user)
    {
        $user->delete();

        return response()->noContent();
    }
}
