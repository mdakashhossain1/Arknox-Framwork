<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Arknox\Contracts\Foundation\Application;
use Arknox\Contracts\Http\Kernel;
use Arknox\Cookie\Middleware\AddQueuedCookiesToResponse;
use Arknox\Cookie\Middleware\EncryptCookies;
use Arknox\Foundation\Http\Middleware\ValidateCsrfToken;
use Arknox\Http\Middleware\SetSecurityHeaders;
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
        $this->app->make(Kernel::class);
        $router = $this->app['router'];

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
        );

        $registrations = [];
        $statics = [];
        $functions = [];
        $native = [];
        $php = [];

        foreach ($router->getRoutes()->getRoutes() as $index => $route) {
            $label = implode('|', $route->methods()) . ' /' . ltrim($route->uri(), '/');
            try {
                if (Str::is((array) config('cors.paths', []), ltrim($route->uri(), '/'))) {
                    throw new Unsupported('CORS paths stay on PHP');
                }
                $compiled = $compiler->compile($route, "route_{$index}", $groups);
            } catch (Unsupported $e) {
                $php[$label] = $e->getMessage();

                continue;
            }

            $name = $route->getName() === null ? 'None' : 'Some(' . Rust::string($route->getName()) . ')';
            $registrations[] = 'router.get(' . Rust::string('/' . ltrim($route->uri(), '/')) . ", Kind::{$compiled['kind']}, {$name}, route_{$index});";
            array_push($statics, ...$compiled['statics']);
            $functions[] = $compiled['function'];
            $native[] = $label;
        }

        $source = "#![allow(unused_parens, unused_mut, unused_variables, clippy::all)]\nuse arknox_native::prelude::*;\n\n"
            . "pub fn register(router: &mut Router) {\n    " . implode("\n    ", $registrations) . "\n}\n\n"
            . implode("\n", $statics) . "\n\n" . implode("\n", $functions);

        return ['native' => $native, 'php' => $php, 'source' => $source];
    }

    /**
     * @param Closure(string): void $output
     */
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
        $output(self::binary($this->app));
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
