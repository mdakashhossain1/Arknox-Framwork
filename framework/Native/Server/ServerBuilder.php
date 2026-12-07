<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Arknox\Contracts\Foundation\Application;
use Arknox\Contracts\Http\Kernel;
use Arknox\Cookie\Middleware\AddQueuedCookiesToResponse;
use Arknox\Cookie\Middleware\EncryptCookies;
use Arknox\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Arknox\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Arknox\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Arknox\Foundation\Http\Middleware\TrimStrings;
use Arknox\Foundation\Http\Middleware\ValidateCsrfToken;
use Arknox\Http\Middleware\HandleCors;
use Arknox\Http\Middleware\SetSecurityHeaders;
use Arknox\Http\Middleware\TrustProxies;
use Arknox\Http\Middleware\ValidatePathEncoding;
use Arknox\Http\Middleware\ValidatePostSize;
use Arknox\Routing\Middleware\SubstituteBindings;
use Arknox\Session\Middleware\StartSession;
use Arknox\Support\Str;
use Arknox\View\Middleware\ShareErrorsFromSession;
use Closure;
use RuntimeException;

final class ServerBuilder
{
    private const WEB_GROUP = [
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        ValidateCsrfToken::class,
        SubstituteBindings::class,
        SetSecurityHeaders::class,
    ];

    private const API_GROUP = [SubstituteBindings::class];

    private const GLOBAL_MIDDLEWARE = [
        ValidatePathEncoding::class, InvokeDeferredCallbacks::class, TrustProxies::class, HandleCors::class,
        PreventRequestsDuringMaintenance::class, ValidatePostSize::class, TrimStrings::class, ConvertEmptyStringsToNull::class,
    ];

    /**
     * The CORS headers HandleCors adds to every response on a CORS path, when they do not depend
     * on the request; null when they do (several or pattern origins).
     *
     * @return list<array{string, string}>|null
     */
    public static function corsHeaders(): ?array
    {
        $cors = (array) config('cors', []);
        $origins = (array) ($cors['allowed_origins'] ?? []);
        $credentials = (bool) ($cors['supports_credentials'] ?? false);
        $exposed = (array) ($cors['exposed_headers'] ?? []);

        if (in_array('*', $origins, true) && ! $credentials) {
            $headers = [['Access-Control-Allow-Origin', '*']];
        } elseif (count($origins) === 1 && ! in_array('*', $origins, true) && ($cors['allowed_origins_patterns'] ?? []) === []) {
            $headers = [['Access-Control-Allow-Origin', (string) array_values($origins)[0]]];
            if ($credentials) {
                $headers[] = ['Access-Control-Allow-Credentials', 'true'];
            }
        } else {
            return null;
        }
        if ($exposed !== []) {
            $headers[] = ['Access-Control-Expose-Headers', implode(', ', $exposed)];
        }

        return $headers;
    }

    private static function corsApplies(string $uri): bool
    {
        $static = strstr($uri, '{', true);
        foreach ((array) config('cors.paths', []) as $path) {
            $path = ltrim((string) $path, '/');
            if ($static === false) {
                if (Str::is($path, $uri)) {
                    return true;
                }

                continue;
            }
            $prefix = rtrim($path, '*');
            if (str_contains($prefix, '*')) {
                throw new Unsupported('CORS path patterns with an inner * are not compiled for routes with parameters');
            }
            if (str_ends_with($path, '*') && str_starts_with($static, $prefix)) {
                return true;
            }
            if (str_starts_with($prefix, $static)) {
                throw new Unsupported('whether CORS applies depends on the route parameter');
            }
        }

        return false;
    }

    public function __construct(private readonly Application $app)
    {
    }

    public static function directory(Application $app): string
    {
        return $app->storagePath('framework/native');
    }

    public static function binary(Application $app): string
    {
        return self::directory($app) . DIRECTORY_SEPARATOR . 'arknox-server' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    }

    /**
     * @return array{native: list<string>, php: array<string, string>}
     */
    public function generate(): array
    {
        $result = $this->compile();
        $this->writeCrate($result['source']);

        return ['native' => $result['native'], 'php' => $result['php']];
    }

    /**
     * @return array{native: list<string>, php: array<string, string>, source: string}
     */
    public function compile(): array
    {
        $kernel = $this->app->make(Kernel::class);
        $router = $this->app['router'];
        $customGlobal = array_values(array_diff($kernel->getGlobalMiddleware(), self::GLOBAL_MIDDLEWARE)) !== [];

        $groups = [];
        $registered = $router->getMiddlewareGroups();
        if (($registered['web'] ?? null) === self::WEB_GROUP) {
            $groups['web'] = 'Web';
        }
        if (($registered['api'] ?? null) === self::API_GROUP) {
            $groups['api'] = 'Api';
        }

        $constants = new ConstantEvaluator();
        $compiler = new RouteCompiler(
            $constants,
            new QueryCompiler($constants, (string) config('database.connections.sqlite.database')),
            new ViewCompiler($this->app['view'], $this->app['blade.compiler'], $constants),
            new CodeCompiler($constants, new QueryChainCompiler($constants, new ModelCompiler())),
        );

        $registrations = [];
        $statics = [];
        $functions = [];
        $native = [];
        $php = [];

        $routes = $router->getRoutes()->getRoutes();
        usort($routes, fn ($a, $b) => (int) $a->isFallback <=> (int) $b->isFallback);
        $cors = self::corsHeaders();

        foreach ($routes as $index => $route) {
            $uri = ltrim($route->uri(), '/');
            $methods = '&[' . implode(', ', array_map(fn (string $m) => Rust::string($m), $route->methods())) . ']';
            $label = implode('|', $route->methods()) . ' /' . $uri;
            try {
                if ($customGlobal) {
                    throw new Unsupported('the application adds global middleware the native server does not run');
                }
                $corsApplies = self::corsApplies($uri);
                if ($corsApplies && $cors === null) {
                    throw new Unsupported('CORS with several or pattern origins stays on PHP');
                }
                $compiled = $compiler->compile($route, "route_{$index}", $groups);
            } catch (Unsupported $e) {
                $php[$label] = $e->getMessage();
                $constrained = array_map(fn (string $n) => Rust::string($n), array_keys($route->wheres));
                $registrations[] = "router.php({$methods}, " . Rust::string('/' . $uri) . ', &[' . implode(', ', $constrained) . ']);';

                continue;
            }

            $name = $route->getName() === null ? 'None' : 'Some(' . Rust::string($route->getName()) . ')';
            $constraints = implode(', ', array_map(fn (string $n, string $c) => '(' . Rust::string($n) . ", {$c})", array_keys($compiled['constraints']), $compiled['constraints']));
            $registrations[] = "router.native({$methods}, " . Rust::string('/' . $uri) . ", &[{$constraints}], Kind::{$compiled['kind']}, {$name}, " . ($corsApplies ? 'true' : 'false') . ", route_{$index});";
            array_push($statics, ...$compiled['statics']);
            $functions[] = $compiled['function'];
            $native[] = $label;
        }

        $source = "#![allow(unused_parens, unused_braces, unused_mut, unused_variables, dead_code, clippy::all)]\nuse arknox_native::prelude::*;\n\n"
            . "pub fn register(router: &mut Router) {\n    " . implode("\n    ", $registrations) . "\n}\n\n"
            . implode("\n", $statics) . "\n\n" . implode("\n", $functions);

        return ['native' => $native, 'php' => $php, 'source' => $source];
    }

    /**
     * @param Closure(string): void $output
     */
    public function isBuilt(string $source): bool
    {
        return is_file(self::binary($this->app)) && @file_get_contents($this->fingerprintPath()) === $this->fingerprint($source);
    }

    public function canBuild(): bool
    {
        return $this->cargo() !== null;
    }

    public function build(Closure $output): void
    {
        $cargo = $this->cargo() ?? throw new RuntimeException('cargo was not found. Install Rust from https://rustup.rs to build the native server.');
        $crate = self::directory($this->app) . DIRECTORY_SEPARATOR . 'app';
        $target = self::directory($this->app) . DIRECTORY_SEPARATOR . 'target';

        $process = proc_open(
            [$cargo, 'build', '--release', '--quiet', '--manifest-path', $crate . DIRECTORY_SEPARATOR . 'Cargo.toml', '--target-dir', $target],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (! is_resource($process)) {
            throw new RuntimeException('cargo could not be started');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException("cargo failed to build the native server (this is an Arknox compiler bug):\n" . $stdout . $stderr);
        }

        $built = $target . DIRECTORY_SEPARATOR . 'release' . DIRECTORY_SEPARATOR . 'arknox-server' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        if (! @copy($built, self::binary($this->app))) {
            throw new RuntimeException('cannot write ' . self::binary($this->app) . '; stop the running native server and try again');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod(self::binary($this->app), 0755);
        }
        file_put_contents($this->fingerprintPath(), $this->fingerprint((string) file_get_contents($crate . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'routes.rs')));
        $output(self::binary($this->app));
    }

    private function fingerprint(string $source): string
    {
        $runtime = glob(__DIR__ . '/runtime/src/*.rs') ?: [];
        sort($runtime);
        $parts = array_map(fn (string $file) => (string) file_get_contents($file), [...$runtime, __DIR__ . '/runtime/Cargo.toml']);

        return hash('sha256', $source . '|' . implode('|', $parts));
    }

    private function fingerprintPath(): string
    {
        return self::directory($this->app) . DIRECTORY_SEPARATOR . 'build.sha256';
    }

    private function writeCrate(string $routes): void
    {
        $crate = self::directory($this->app) . DIRECTORY_SEPARATOR . 'app';
        @mkdir($crate . DIRECTORY_SEPARATOR . 'src', 0755, true);

        $runtime = str_replace('\\', '/', dirname(__DIR__) . '/Server/runtime');

        file_put_contents($crate . '/Cargo.toml', <<<TOML
            [package]
            name = "arknox-server"
            version = "0.1.0"
            edition = "2021"
            publish = false

            [dependencies]
            arknox-native = { path = "{$runtime}" }

            [profile.release]
            opt-level = 3
            lto = "fat"
            codegen-units = 1
            debug = false

            [workspace]

            TOML);
        file_put_contents($crate . '/src/main.rs', "mod routes;\n\nfn main() {\n    arknox_native::run(routes::register);\n}\n");
        file_put_contents($crate . '/src/routes.rs', $routes);
    }

    private function cargo(): ?string
    {
        $home = getenv('USERPROFILE') ?: getenv('HOME');
        $candidates = array_filter([getenv('ARKNOX_CARGO') ?: null, 'cargo', $home ? $home . '/.cargo/bin/cargo' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '') : null]);

        foreach ($candidates as $candidate) {
            $process = @proc_open([$candidate, '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (! is_resource($process)) {
                continue;
            }
            $version = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) === 0 && str_starts_with($version, 'cargo ')) {
                return $candidate;
            }
        }

        return null;
    }
}
