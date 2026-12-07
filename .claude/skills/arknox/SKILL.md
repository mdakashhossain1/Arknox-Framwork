---
name: arknox
description: Build, extend, debug and deploy applications on the Arknox PHP framework (Laravel 12.75 core with the Arknox namespace, the `php arknox` CLI, the turbo multi-worker server, the PHP-to-machine-code compiler, built-in AI SEO and security headers). Use this whenever a project has an `arknox` file in its root, requires `arknox/framework` in composer.json, imports `Arknox\` classes, or the user mentions Arknox. It explains how Laravel knowledge maps onto Arknox, the rules for code that runs under the persistent turbo server, and the professional and security standards every change must meet.
---

# Arknox Framework

Arknox is the **Laravel 12.75 framework** (MIT) published under its own name, plus a few additions. Everything you know about Laravel 12 applies, with a small set of renames. Most mistakes on Arknox come from writing Laravel text literally (`php artisan`, `use Illuminate\...`) or from writing code that is unsafe in a long-running worker.

## 1. First, orient yourself

Before writing code in an Arknox project:

1. Read `composer.json` (confirm `arknox/framework`, PHP `^8.2`), `bootstrap/app.php` (routing, middleware, exceptions), and `routes/web.php` / `routes/api.php`.
2. Run `php arknox about` and `php arknox route:list` to see the real configuration instead of guessing.
3. Check `.env` for `DB_CONNECTION`, `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION`.
4. Check whether the app is deployed with `php arknox serve --turbo`. If it is, every rule in section 5 is mandatory.

## 2. Laravel to Arknox: what is renamed

| Laravel | Arknox |
| :--- | :--- |
| `php artisan ...` | `php arknox ...` (every Artisan command exists with the same name and options) |
| `use Illuminate\...` | `use Arknox\...` (same sub-namespace, e.g. `Illuminate\Support\Facades\Route` becomes `Arknox\Support\Facades\Route`) |
| `laravel/framework` | `arknox/framework` (it declares `replace` for `laravel/framework` and all `illuminate/*` packages) |
| `laravel/laravel` skeleton | `composer create-project arknox/arknox my-app` |
| `LARAVEL_START` | `ARKNOX_START` |
| `extra.laravel` in a package's composer.json | `extra.arknox` (`extra.laravel` is still read) |

Unchanged: the `App\` namespace, the folder structure, `config/*.php`, `.env` keys (`APP_*`, `DB_*`, `SESSION_*`...), Blade, Eloquent, migrations, queues, events, mail, notifications, broadcasting, the scheduler, validation, policies, the HTTP client, `vendor/bin/phpunit`.

**Laravel packages work unchanged.** An autoloader aliases every `Illuminate\*` class to `Arknox\*` and the container treats both names as the same binding, so `composer require laravel/sanctum` or `spatie/laravel-permission` installs and auto-registers. In the application's own code, always write `Arknox\`.

**Version limits:** the core is Laravel 12.75 and the minimum PHP is 8.2. Do not use Laravel 13-only APIs, and do not use PHP 8.3+ syntax unless `composer.json` requires a newer PHP: no typed class constants, no `#[\Override]`, no `json_validate()`, no dynamic class constant fetch, no PHP 8.4 property hooks or asymmetric visibility.

For the full mapping, the directory layout and package compatibility notes, read [references/laravel-mapping.md](references/laravel-mapping.md).

## 3. What Arknox adds

| Feature | Use it like this | Details |
| :--- | :--- | :--- |
| Turbo server | `php arknox serve --turbo --workers=auto` | [references/turbo.md](references/turbo.md) |
| Native server (VPS) | `php arknox build:server`, then `php arknox serve --native` | [references/native-server.md](references/native-server.md) |
| Native compiler | `php arknox build:native module.php --dll`, then `NativeLibrary::load()` | [references/native-compiler.md](references/native-compiler.md) |
| Traditional and AI SEO | `seo([...])`, `{!! seo_meta() !!}`, `config/seo.php`; `/robots.txt`, `/sitemap.xml`, `/llms.txt` are automatic | [references/seo.md](references/seo.md) |
| Security headers | On for every `web` route; configure in `config/security.php` | [references/security.md](references/security.md) |
| Modules (built in, no package) | `php arknox make:module Blog`, then `make:model Post --module=Blog -mf` | [references/modules.md](references/modules.md) |
| PHP upgrade tooling | `php arknox upgrade:check --target=8.4`, `php arknox upgrade:fix` | section 7 |

## 4. How to build a feature

Follow Laravel 12 conventions exactly; Arknox adds no new patterns for ordinary features. The standard path:

1. **Schema:** `php arknox make:model Post -mf` then edit the migration. Never edit a migration that has already run in production; add a new one.
2. **Validation:** `php arknox make:request StorePostRequest`. Put every rule there; controllers receive `$request->validated()` only.
3. **Authorization:** `php arknox make:policy PostPolicy --model=Post`, then `$this->authorize(...)` or `Gate::authorize(...)` in the controller, or `can:` middleware on the route.
4. **Controller:** `php arknox make:controller PostController --resource --model=Post`. Keep it thin: validate, authorize, call the model or a service, return a response.
5. **Routes:** browser pages in `routes/web.php` (sessions, CSRF, security headers); stateless JSON in `routes/api.php` (prefix `/api`, no session cost).
6. **Output:** Blade views (`resources/views/*.blade.php`; Blade is the only template engine, never Twig) or API Resources (`make:resource`) for JSON.
7. **Tests:** `php arknox make:test PostTest` and cover the happy path, validation failure and unauthorized access. Run `vendor/bin/phpunit`.
8. **Verify:** `php arknox route:list`, run the tests, and open the page or call the endpoint.

A complete worked example (model, request, policy, controller, routes, views, tests) is in [references/feature-recipe.md](references/feature-recipe.md).

## 5. Rules for turbo-safe code (mandatory when the app runs on `serve --turbo`)

Under turbo the application boots once and stays in memory, and several worker processes run side by side. Code that is fine under PHP-FPM can leak data between users here.

- **No per-request state in static properties or singletons.** Use `$this->app->scoped(...)` for services that hold request or user data; scoped instances are reset after every request.
- **Never cache the request, the user or the session in a constructor of a singleton.** Resolve them when needed: `request()`, `auth()->user()`, or inject them into the controller method.
- **Never call `exit()`, `die()` or `dd()` in request code.** They end the worker process. Throw an exception or return a response; use `dump()` or logging while debugging.
- **Do not mutate config at runtime** (`config(['x' => ...])` inside a request) unless you restore it; the change persists for every later request on that worker.
- **No `echo`, `header()`, `setcookie()` or direct `$_GET`/`$_POST`/`$_SERVER` access.** Always use the `Request` object and return a `Response`.
- **Multipart file uploads are not supported by turbo yet**, and streamed responses are buffered. Serve upload and streaming endpoints through PHP-FPM, or keep them on a separate host.
- **Workers are separate processes.** In-memory state is never shared between them; use the cache, the database or Redis for anything shared.
- **Sessions with several workers:** SQLite allows one writer at a time, so database sessions on SQLite limit multi-worker throughput. Use Redis (or `cookie` sessions for small payloads) in production.

## 6. Security and professional standards (apply to every change)

- **Validate all input** with Form Requests or `$request->validate()`. Never trust route parameters, headers, cookies or uploaded file names.
- **Authorize every action** that reads or changes a user's data (policies or gates). Validation is not authorization.
- **Mass assignment:** define `$fillable` on every model; never `$guarded = []` with `$request->all()`. Pass `$request->validated()` to `create()`/`update()`.
- **SQL:** use Eloquent or the query builder with bindings. Never interpolate input into `DB::raw()`, `whereRaw()`, `orderByRaw()` or column names; whitelist sortable columns.
- **Output escaping:** `{{ }}` in Blade. Use `{!! !!}` only for HTML you generated and trust, never for user input.
- **CSRF:** every HTML form needs `@csrf`. Do not exclude routes from CSRF to make a bug go away.
- **Passwords and secrets:** `Hash::make()` (bcrypt/argon2id), `Crypt` for reversible secrets, credentials only in `.env` (never committed, never logged). Production must have `APP_DEBUG=false`.
- **Rate limiting:** `throttle:` middleware on login, registration, password reset and any expensive or public API.
- **Files:** validate `mimes`/`max`, store with `Storage` under generated names, never serve user uploads from `public/` with their original names.
- **HTTP security:** keep the security headers on, set `SECURITY_CSP` for a strict Content-Security-Policy, serve over HTTPS (HSTS is sent automatically on HTTPS).
- **Queries and performance:** eager load relationships (`with()`) to avoid N+1 queries, paginate lists, move slow work (mail, exports, external APIs) to queued jobs, and add database indexes for columns you filter or sort on.
- **Errors and logs:** report exceptions through the handler; log context, never tokens, passwords or full card numbers.
- **Dependencies:** run `composer audit` before release; keep `composer.lock` committed.
- **Tests:** every feature ships with Feature tests (HTTP level) and, where logic is non-trivial, Unit tests. A change is done when `vendor/bin/phpunit` passes.

The full checklist with code examples is in [references/security.md](references/security.md).

## 7. Commands you will use

```bash
php arknox serve --turbo --workers=auto        # production-style server, one worker per CPU core
php arknox serve                               # plain PHP development server
php arknox make:model Post -mfsc               # model + migration + factory + seeder + controller
php arknox make:module Blog                    # self-contained module; add --module=Blog to any make:* command
php arknox make:request / make:policy / make:resource / make:job / make:event / make:test
php arknox migrate                             # migrate:fresh --seed to rebuild locally
php arknox route:list | config:show app | db:show | about
php arknox optimize                            # cache config, routes, events and views for production
php arknox upgrade:check --target=8.4          # report PHP deprecations; upgrade:fix applies safe fixes
php arknox build:server --dry-run              # which routes compile to the native server, and why not
php arknox build:native module.php --dll       # compile a hot int/bool function to machine code
vendor/bin/phpunit                             # run the tests
```

## 8. Common mistakes to avoid

- Writing `php artisan` or `use Illuminate\...` in new application code.
- Creating `app/Http/Kernel.php`, `app/Console/Kernel.php` or `RouteServiceProvider`. Laravel 12 structure: middleware, routing and exception handling live in `bootstrap/app.php`; providers in `bootstrap/providers.php`.
- Adding Twig or another template engine. Arknox uses Blade only.
- Installing a modules package (nwidart/laravel-modules and similar) or editing composer.json for module classes. Modules are built in.
- Assuming the native compiler accepts any PHP. It accepts a strict `int`/`bool` subset only (see its reference).
- Storing request data in static properties or singletons, or calling `dd()`/`exit()`, in an app that runs on turbo.
- Reporting performance numbers you did not measure. The measured results are in `BENCHMARK_REPORT.md`.
