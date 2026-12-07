# Instructions for AI coding agents

This is an **Arknox** application. Arknox is the Laravel 12.75 framework under the `Arknox` name, plus a turbo multi-worker server, a PHP-to-machine-code compiler, built-in AI SEO and security headers.

Read `.claude/skills/arknox/SKILL.md` before writing code. It is the full guide; the essentials:

- Use `php arknox` wherever Laravel docs say `php artisan`, and `use Arknox\...` wherever they say `use Illuminate\...`. Everything else in the Laravel 12 docs applies unchanged.
- Laravel 12 structure: middleware, routing and exceptions in `bootstrap/app.php`; no `app/Http/Kernel.php` or `RouteServiceProvider`. Blade is the only template engine.
- PHP 8.2 minimum and the Laravel 12.75 core: no PHP 8.3+ syntax and no Laravel 13-only APIs unless `composer.json` says otherwise.
- Code must be safe under `php arknox serve --turbo`: no per-request data in static properties or singletons (use `scoped` bindings), no `exit()`, `die()` or `dd()`, no superglobals or `echo`/`header()`; return responses.
- Security on every change: Form Request validation, policies for authorization, `$fillable` plus `$request->validated()`, query builder bindings only, `{{ }}` escaping, `@csrf`, `throttle` on auth routes, secrets only in `.env`.
- A change is done when `vendor/bin/phpunit` passes. Add Feature tests for new behaviour, including validation failures and forbidden access.
- Do not invent performance numbers; measured results are in `BENCHMARK_REPORT.md`.

Detailed references: `.claude/skills/arknox/references/` (Laravel mapping, turbo, native compiler, SEO, security checklist, a complete feature example).
