<p align="center">
  <img src="public/img/arknox-logo.svg" alt="Arknox Framework" width="420">
</p>

<p align="center">
  <strong>Every Laravel 12 feature, plus a built-in turbo server, a PHP to machine-code compiler and AI SEO.</strong>
</p>

<p align="center">
  <a href="https://mdakashhossain1.github.io/Arknox-Framwork/"><img src="https://img.shields.io/badge/Website-Landing%20page-FF4500?style=for-the-badge" alt="Website"></a>
  <a href="https://packagist.org/packages/arknox/arknox"><img src="https://img.shields.io/packagist/v/arknox/arknox?style=for-the-badge&color=FF4500&label=Packagist" alt="Packagist"></a>
  <a href="https://www.php.net/"><img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.2+"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-10B981?style=for-the-badge" alt="MIT License"></a>
</p>

<p align="center">
  <a href="https://mdakashhossain1.github.io/Arknox-Framwork/">Website</a> ·
  <a href="#quick-start">Quick start</a> ·
  <a href="#measured-performance">Benchmarks</a> ·
  <a href="#commands">Commands</a> ·
  <a href="BENCHMARK_REPORT.md">Full benchmark report</a>
</p>

---

## What is Arknox?

Arknox is a full-stack PHP framework built on the **Laravel 12.75 core** (MIT). Routing, the service container, Eloquent, Blade, queues, events, mail, notifications, broadcasting, the scheduler, validation and authentication all work exactly as in Laravel, so the [Laravel 12 documentation](https://laravel.com/docs/12.x) applies to the core.

On top of that core, Arknox adds:

| Addition | What it does | Command / entry point |
| :--- | :--- | :--- |
| **Turbo server** | Boots the app once and keeps it in memory, with OPcache + JIT on and one worker per CPU core. Every request still runs the full HTTP kernel, middleware, sessions and Eloquent, with per-request state reset. | `php arknox serve --turbo --workers=auto` |
| **Native server** | Compiles eligible Laravel routes (closures, `Route::view`, Eloquent queries, Blade views) into a Rust HTTP server with the same responses, cookies and sessions as PHP. Every other route is proxied to turbo workers. For VPS deployments. | `php arknox build:server`, `php arknox serve --native` |
| **Native compiler** | Compiles strict, typed PHP to x86-64 machine code: a Windows `.exe`, or a `.dll` you call from PHP through FFI. Rust-style error messages. | `php arknox build:native` |
| **Traditional & AI SEO** | Meta, OpenGraph, Twitter Cards and JSON-LD helpers; `/robots.txt`, `/sitemap.xml`, `/llms.txt` and `/llms-full.txt` served automatically. | `seo()`, `seo_meta()`, `config/seo.php` |
| **Security headers** | `X-Frame-Options`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, COOP on every web response; optional CSP; HSTS on HTTPS. | `config/security.php` |
| **PHP upgrade tooling** | Scans your code for PHP 8.2 to 8.5 deprecations and applies safe fixes with backups and lint checks. | `php arknox upgrade:check`, `upgrade:fix` |
| **Laravel ecosystem compatibility** | Laravel packages install and auto-register unchanged. `Illuminate\*` classes resolve to `Arknox\*`. Tested with Sanctum and Spatie Permission. | automatic |

---

## Quick start

Requirements: **PHP 8.2+**, **Composer 2**, and **Node.js 20+** for the frontend.

```bash
composer create-project arknox/arknox my-app
cd my-app
npm install && npm run build
php arknox serve --turbo --workers=auto
```

`create-project` copies `.env`, generates the app key, creates the SQLite database and runs the migrations. Open <http://127.0.0.1:8000>.

| URL | Shows |
| :--- | :--- |
| `/` | Welcome page |
| `/react` | React 19 page built by Vite |
| `/health`, `/api/health`, `/up` | Framework, database and cache health checks |
| `/robots.txt`, `/sitemap.xml`, `/llms.txt` | Generated SEO files |

To work on the framework itself, clone this repository instead and run `composer install`, `cp .env.example .env`, `php arknox key:generate` and `php arknox migrate`.

---

## Measured performance

Official Laravel 12.75 skeleton against Arknox on the same machine: Windows 10, 12 logical CPUs, PHP 8.2.12 with OPcache, SQLite in WAL mode, identical routes, data (100 users) and caches, `APP_DEBUG=false`. Apache Bench, 2,000 requests per row after warm-up, concurrency 1.

### With Laravel's default database sessions

| Route | Laravel 12 (`php -S`) | Arknox `--turbo` | Speedup | Turbo + keep-alive | Speedup |
| :--- | ---: | ---: | ---: | ---: | ---: |
| JSON response | 177.9 req/s | **784.8 req/s** | **4.41x** (+341%) | **1,001.1 req/s** | **5.63x** (+463%) |
| Eloquent query | 152.8 req/s | **627.9 req/s** | **4.11x** (+311%) | **773.1 req/s** | **5.06x** (+406%) |
| Blade view | 164.3 req/s | **677.6 req/s** | **4.12x** (+312%) | **850.0 req/s** | **5.17x** (+417%) |

### Stateless (`SESSION_DRIVER=array`, API style)

| Route | Laravel 12 (`php -S`) | Arknox `--turbo` | Speedup | Turbo + keep-alive | Speedup |
| :--- | ---: | ---: | ---: | ---: | ---: |
| JSON response | 358.2 req/s | **1,024.9 req/s** | **2.86x** | **1,366.8 req/s** | **3.82x** |
| Eloquent query | 224.9 req/s | **752.2 req/s** | **3.34x** | **962.1 req/s** | **4.28x** |
| Blade view | 328.1 req/s | **856.2 req/s** | **2.61x** | **1,103.7 req/s** | **3.36x** |

### Native compiler

CPU-bound functions compiled to a DLL and called from PHP, compared with the same function in PHP:

| Function | Rust/LLVM backend vs PHP | vs PHP + JIT | Pure-PHP x64 backend vs PHP | vs PHP + JIT |
| :--- | ---: | ---: | ---: | ---: |
| `fib(32)` (recursion) | **34x** | **10.7x** | **16x** | **5.4x** |
| `collatz` (branches) | **23x** | 1.1x | **20x** | 1.0x |
| `countPrimes` (loops) | **12x** | 1.3x | **10x** | 1.1x |

A compiled `.exe` peaks at **2.4 to 2.7 MB** of RAM (a 4 to 5 KB file), while the same program in PHP peaks at **21 to 27 MB**.

### More cores, JIT, and Laravel on Apache

At 16 concurrent connections with OPcache and JIT on for every server, Arknox `--workers=auto` against Laravel on Apache (mod_php, 64 threads):

| Route | Laravel on Apache | Arknox `--workers=auto` | Speedup | Laravel on Apache, array sessions | Arknox, array sessions | Speedup |
| :--- | ---: | ---: | ---: | ---: | ---: | ---: |
| JSON response | 240 req/s | **1,877 req/s** | **7.8x** (+682%) | 2,128 req/s | **5,120 req/s** | **2.4x** (+141%) |
| Eloquent query | 245 req/s | **1,665 req/s** | **6.8x** (+580%) | 925 req/s | **6,809 req/s** | **7.4x** (+636%) |
| Blade view | 268 req/s | **1,603 req/s** | **6.0x** (+498%) | 2,023 req/s | **7,561 req/s** | **3.7x** (+274%) |

Against Laravel on `php -S` that is 10x to 29x. On the health page 8 workers served **10,328 req/s** (4.5x one worker). JIT alone adds 12% to 34%.

### Native server against Laravel Rust

`php arknox serve --native` against the [`laravel-rust`](https://crates.io/crates/laravel-rust) 0.2.0 skeleton on the same machine, both on SQLite in WAL mode with `synchronous=normal`, measured with `oha` (16 connections, 60,000 requests per route, no failed requests):

| Route | Laravel Rust | Arknox Native | Speedup |
| :--- | ---: | ---: | ---: |
| JSON response, database sessions | 4,162 req/s | **17,281 req/s** | **4.2x** |
| Eloquent query, database sessions | 2,862 req/s | **13,605 req/s** | **4.8x** |
| Blade view, database sessions | 3,685 req/s | **14,292 req/s** | **3.9x** |
| JSON response, cookie sessions | 100,741 req/s | **117,357 req/s** | **1.17x** |
| Eloquent query, cookie sessions | 28,417 req/s | **103,096 req/s** | **3.6x** |
| Blade view, cookie sessions | 76,145 req/s | **106,304 req/s** | **1.4x** |

Every response body and header matched the PHP version byte for byte (only the random CSRF token differs), and the session is shared with PHP in both directions. The database-session lead comes from group commit: one writer thread commits the sessions of all waiting requests in a single transaction, and each request still waits until its row is committed. Constant JSON is computed at build time.

On a JSON CRUD API written with controllers, FormRequests and Eloquent (route model binding, `create`, `update`, `delete`), the compiled routes served 45,000 to 124,000 req/s against Laravel Rust's 8,000 to 107,000. **This holds only for routes the native server compiles.** A route that stays on PHP turbo was 55% to 90% slower than Laravel Rust in the same test. Native database access is SQLite only, and Laravel Octane has not been measured. Details: [BENCHMARK_REPORT.md, section 7](BENCHMARK_REPORT.md#7-api-crud-controllers-formrequests-and-eloquent-against-laravel-rust).

### What this means

- **On `php -S` or PHP-FPM, Arknox and Laravel run at the same speed** (within run-to-run noise). The request path is the same code; the gains come from the turbo server and the compiler.
- **Turbo is stable:** a 21,000-request soak test at concurrency 8 had 0 failures and memory stayed flat at about 73 MB.
- **Memory:** Laravel on `php -S` 52.4 MB, Arknox on `php -S` 51.0 MB, Arknox turbo 72.4 MB (one long-lived process; about 48 MB private memory per extra worker).
- **Shared storage does not scale with workers:** SQLite allows one writer at a time and file sessions are slow on Windows. Use Redis or cookie sessions when running several workers.
- **The compiler speeds up CPU-bound code**, not database or network I/O.

Method, raw numbers and reproduction steps: [BENCHMARK_REPORT.md](BENCHMARK_REPORT.md).

---

## Arknox compared with Laravel 12

| | Arknox | Laravel 12 |
| :--- | :--- | :--- |
| Eloquent, Blade, queues, events, mail, scheduler, auth, validation | ✅ Same core | ✅ |
| Persistent server | ✅ Built in, multi-worker, Windows/macOS/Linux, no extensions | ➖ Octane + Swoole, RoadRunner or FrankenPHP |
| Compile PHP to machine code | ✅ `build:native` | ❌ |
| `llms.txt`, sitemap, robots, JSON-LD | ✅ Built in | ➖ Third-party packages |
| Security headers by default | ✅ | ➖ Write your own middleware |
| PHP upgrade checker and fixer | ✅ `upgrade:check` / `upgrade:fix` | ➖ Rector or Laravel Shift |
| Laravel packages | ✅ Compatible | ✅ Native |
| Official hosting (Forge, Cloud, Vapor) and Nova | ❌ | ✅ |
| Community and documentation | ➖ New project | ✅ Large and mature |
| Newest major version | ➖ 12.75 core | ✅ Laravel 13 (PHP 8.3+) |

### Rating

| Category | Arknox | Laravel 12 | Symfony | CodeIgniter |
| :--- | :---: | :---: | :---: | :---: |
| Throughput with no extra infrastructure | ⭐⭐⭐⭐⭐ | ⭐⭐⭐ | ⭐⭐⭐ | ⭐⭐⭐ |
| Native code compilation | ⭐⭐⭐⭐⭐ | ⭐ | ⭐ | ⭐ |
| Full-stack feature set | ⭐⭐⭐⭐⭐ | ⭐⭐⭐⭐⭐ | ⭐⭐⭐⭐ | ⭐⭐⭐ |
| Traditional & AI SEO built in | ⭐⭐⭐⭐⭐ | ⭐⭐ | ⭐⭐ | ⭐⭐ |
| Security defaults | ⭐⭐⭐⭐⭐ | ⭐⭐⭐⭐ | ⭐⭐⭐⭐ | ⭐⭐⭐ |
| Ecosystem and community | ⭐⭐⭐ | ⭐⭐⭐⭐⭐ | ⭐⭐⭐⭐⭐ | ⭐⭐⭐ |

---

## Commands

All Laravel Artisan commands are available through `php arknox`. Run `php arknox list` for the full list.

### Arknox commands

```bash
php arknox serve --turbo                          # persistent server on 127.0.0.1:8000, JIT on
php arknox serve --turbo --workers=auto           # one worker per CPU core
php arknox serve:turbo --host=0.0.0.0 --port=9000 --workers=8 --max-requests=50000
php arknox serve:turbo --no-jit                   # skip OPcache + JIT for the workers

php arknox build:server                           # compile eligible routes into a native server (needs cargo)
php arknox build:server --dry-run                 # list which routes compile and why the others stay on PHP
php arknox serve --native --workers=auto          # native server in front, PHP turbo workers behind it

php arknox build:native module.php                # native .exe (entry point: function main(): int)
php arknox build:native module.php --dll          # .dll callable from PHP via NativeLibrary
php arknox build:native module.php --backend=x64  # pure-PHP emitter, no external tools
php arknox build:native module.php --backend=rust # Rust + LLVM -O3 (needs rustc)
php arknox build:native module.php --out=build/app.exe

php arknox upgrade:check                          # report PHP 8.2 to 8.5 deprecations
php arknox upgrade:fix                            # apply safe fixes with backups and lint
```

### Everyday commands

```bash
php arknox about                    # environment, drivers, cache status
php arknox serve                    # plain PHP development server
php arknox make:controller PostController --resource
php arknox make:model Post -mfsc    # model + migration + factory + seeder + controller
php arknox make:module Blog         # a self-contained module in modules/Blog
php arknox make:model Post -mf --module=Blog   # any make:* command, inside a module
php arknox make:middleware EnsureTeam
php arknox make:request StorePostRequest
php arknox make:job ProcessPodcast
php arknox migrate                  # run migrations
php arknox migrate:fresh --seed     # rebuild and seed the database
php arknox db:show                  # database overview
php arknox route:list               # registered routes
php arknox queue:work               # process queued jobs
php arknox schedule:work            # run the scheduler
php arknox optimize                 # cache config, routes, events and views
php arknox optimize:clear           # clear all caches
php arknox down / up                # maintenance mode
```

---

## Feature guides

### Native compiler

Supported today: `int` and `bool`, functions, recursion, `if` / `while` / `for`, `echo`. Integer overflow and division by zero panic safely, like Rust.

```php
<?php
// mathlib.php
declare(strict_types=1);

function fib(int $n): int
{
    return $n < 2 ? $n : fib($n - 1) + fib($n - 2);
}
```

```bash
php arknox build:native mathlib.php --dll
```

```php
use Arknox\Native\NativeLibrary;

$lib = NativeLibrary::load('mathlib.dll');   // needs extension=ffi and ffi.enable=1
echo $lib->fib(32);
```

Errors are reported like `rustc`:

```text
error[E0308]: mismatched types
 --> mathlib.php:7:12
  |
7 |     return true;
  |            ^^^^ expected `int`, found `bool`
```

### Turbo server

```bash
php arknox serve --turbo --workers=auto
```

- Workers start with OPcache and the tracing JIT when the PHP install has OPcache (`--no-jit` to skip).
- `--workers=N` or `auto` runs one process per core. On Linux the workers share the port with `SO_REUSEPORT`; on Windows and macOS a small built-in balancer forwards connections. Crashed or recycled (`--max-requests`) workers are restarted, and all workers stop with the supervisor.
- Auth guards, sessions, cookies, locale, query log, log context and scoped bindings are reset after each request.
- Static files under `public/` are served directly.
- Code must be turbo-safe: no per-request data in static properties or singletons (use `scoped` bindings), and no `exit()`, `die()` or `dd()`.
- For production, run it behind Nginx or Caddy with HTTPS, under a process supervisor, and use Redis for sessions and cache with several workers.

### Native server

```bash
php arknox build:server
php arknox serve --native --host=0.0.0.0 --port=8000 --workers=auto
```

- `build:server` reads your routes, compiles the ones it can into a Rust crate under `storage/framework/native/` and builds it with cargo (release, LTO). `--dry-run` lists every route with the reason it stays on PHP.
- Compiled today: `GET` routes without parameters in the `web` or `api` group whose action is a closure returning an array, a string, an Eloquent query (`where`, `orderBy`, `limit`, `get`, `count`, `first`, `find`) or `view()`, and `Route::view`. Blade views with `{{ }}`, `@foreach` (with `$loop`), `@if` and `@csrf` over constant data compile; anything else falls back.
- `serve --native` starts the binary on the public port and turbo workers on an internal port. Uncompiled routes, non-`GET` requests, sessions holding objects or a logged-in user, and maintenance mode are proxied to PHP.
- Responses match PHP: `EncryptCookies` (AES-256-CBC), `StartSession` with the database or cookie driver, `XSRF-TOKEN`, the security headers and `json_encode` formatting.
- Needs Rust on the server and SQLite as the default connection for compiled queries. Rebuild after changing compiled routes or views.

### Modules

Modules are built in; there is no package to install. Each folder in `modules/` with a `module.json` file is a module, and it is laid out like a small Arknox app:

```text
modules/Blog/
  module.json                 {"name": "Blog", "enabled": true}
  app/                        Modules\Blog\ (Http/Controllers, Models, Providers, Console/Commands, ...)
  config/config.php           config('blog.*'); config/limits.php is config('blog.limits.*')
  database/migrations/        run by php arknox migrate
  database/factories/         Modules\Blog\Database\Factories\
  database/seeders/           Modules\Blog\Database\Seeders\
  lang/                       __('blog::messages.key')
  resources/views/            view('blog::index')
  routes/web.php              web middleware group
  routes/api.php              api middleware group, /api prefix
  tests/                      Modules\Blog\Tests\, run by vendor/bin/phpunit
```

```bash
php arknox make:module Blog
php arknox make:model Post --module=Blog -mfs
php arknox make:controller PostController --module=Blog --api
php arknox make:request StorePostRequest --module=Blog
php arknox make:migration add_slug_to_posts --module=Blog
```

- Classes autoload without editing `composer.json` or running `composer dump-autoload`.
- `app/Providers/BlogServiceProvider.php`, if present, is registered. Commands in `app/Console/Commands` are registered.
- Model factories resolve inside the module (`Modules\Blog\Models\Post` uses `Modules\Blog\Database\Factories\PostFactory`).
- Set `"enabled": false` in `module.json` to switch a module off. Module routes work with `route:cache` and compile to the native server like any other route.
- The folder and the root namespace can be changed with `modules.path` and `modules.namespace` in `config/modules.php` (publish it with `php arknox config:publish modules`).

### SEO

```blade
<head>
    {!! seo_meta(['title' => 'Pricing', 'description' => 'Plans for every team']) !!}
</head>
```

- `/robots.txt` includes rules for AI crawlers (`GPTBot`, `OAI-SearchBot`, `ClaudeBot`, `PerplexityBot`, `Google-Extended`).
- `/sitemap.xml` is generated from your configured pages and every public `GET` route.
- `/llms.txt` and `/llms-full.txt` describe the site for AI agents and RAG systems.
- Configure everything in [config/seo.php](config/seo.php).

### Security

CSRF, rate limiting, session and token guards, gates and policies, Argon2id/Bcrypt hashing and AES-256 encryption come from the core. Arknox adds the security headers above, configured in [config/security.php](config/security.php) (`SECURITY_CSP` turns on the Content-Security-Policy).

### React + Vite

`vite.config.js`, `resources/js/app.jsx` and `resources/css/app.css` are wired with `@vite` and `@viteReactRefresh`. Use `npm run dev` while developing and `npm run build` for production.

---

## Known limitations

- The native server compiles only the route shapes listed above; controllers, route parameters, `POST` forms, authenticated pages and `@extends` layouts run on PHP. Its numbers were measured on Windows; Linux results may differ.
- The compiler supports `int` and `bool` code only (no strings, arrays or floats yet) and produces Windows x64 binaries.
- The turbo server does not handle multipart file uploads yet, and streamed responses are buffered. Serve upload endpoints through PHP-FPM.
- Arknox has no hosting platform of its own; deploy like any PHP app.

---

## Project structure

```text
app/                 controllers, models, providers
bootstrap/app.php    routing, middleware and exception setup
config/              app, database, session, security, seo, ...
database/            migrations, factories, seeders
modules/             self-contained modules (php arknox make:module Blog)
framework/           the framework (Arknox\ namespace)
  Native/            compiler: analyzer, x86-64 assembler, PE writer, Rust backend
  Server/            turbo server
  Seo/               SEO manager, controller, facade, helpers
  Modules/           module discovery, autoloading and make:module
  Compatibility/     upgrade:check / upgrade:fix
  ...                Laravel 12 core: Foundation, Database, View, Routing, Auth, Queue, ...
public/              index.php and built assets
resources/           Blade views, React and CSS
routes/              web.php, api.php, console.php
tests/               PHPUnit Feature and Unit tests
.claude/skills/      AI skill that teaches coding agents how to build on Arknox
docs/                GitHub Pages landing page
```

## Tests

```bash
vendor/bin/phpunit
```

The suite covers the pages, SEO endpoints, security headers, the session handler, the native compiler and a real multi-worker turbo server. GitHub Actions runs it on Linux (PHP 8.2, 8.3, 8.4) and Windows.

## Building with AI agents

Arknox ships an AI skill so coding agents know how to use the framework correctly: how Laravel docs map onto Arknox, turbo-safe code rules, the compiler's language, SEO, and a security checklist with a complete worked feature.

- **Claude Code** loads `.claude/skills/arknox/` automatically in an Arknox project.
- **Other agents** (Codex, Cursor, Copilot, Gemini and others) read `AGENTS.md`, which points to the same skill.
- **Any other project or chat:** copy `.claude/skills/arknox/` into your agent's skills folder, or paste `SKILL.md` into the conversation.

## Production checklist

- `APP_ENV=production`, `APP_DEBUG=false`, app key set
- `composer install --no-dev --optimize-autoloader` and `npm run build`
- `php arknox migrate --force`
- `php arknox optimize`
- Serve `public/` with Nginx or Apache + PHP-FPM, or run `php arknox serve --turbo` behind a reverse proxy

## Packages

| Package | Purpose |
| :--- | :--- |
| [`arknox/arknox`](https://packagist.org/packages/arknox/arknox) | Application skeleton for `composer create-project` |
| [`arknox/framework`](https://packagist.org/packages/arknox/framework) | The framework, required by the skeleton |

## License

Arknox is open-source software under the [MIT License](LICENSE). It includes the Laravel framework, copyright Taylor Otwell, also MIT. Laravel is a trademark of Taylor Otwell; Arknox is an independent project and is not affiliated with Laravel.
