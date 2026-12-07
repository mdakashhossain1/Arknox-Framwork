# Native server

`php arknox build:server` compiles eligible routes into a Rust HTTP server; `php arknox serve --native` runs it in front of PHP turbo workers. Responses, cookies and sessions are identical to PHP, so the same app works with or without it. Use it on a VPS with Rust installed; elsewhere the app runs as normal PHP.

## What compiles

- `GET` routes without parameters or a domain, with only the `web` or `api` middleware group (no CORS path).
- `Route::view(...)`, or a closure that is an arrow function or a single `return` of:
  - a constant array or string,
  - an array of constants and Eloquent queries (`where`, `orderBy`, `limit`, `select`, then `get`, `all`, `count`, `first`, `find`) on the default SQLite connection,
  - `view('name', [constant data])`.
- Blade with `{{ }}`, `{!! !!}`, `@foreach` with `$loop`, `@if`/`@else`, `@csrf`, `config()` and pure functions over constant data.

Everything else stays on PHP and is proxied: controllers, route parameters, `POST`, authenticated sessions, `@extends`, accessors, `$appends`. `php arknox build:server --dry-run` prints the reason for each route.

## Writing routes that compile

```php
Route::get('/stats', fn () => [
    'users' => User::count(),
    'latest' => User::orderByDesc('id')->limit(5)->get(['id', 'name']),
]);
Route::view('/pricing', 'pricing', ['plans' => ['Basic', 'Pro']]);
```

## Rules

- Rebuild (`php arknox build:server`) after changing a compiled route, view or model casts.
- Do not rely on native mode for behaviour: a route must give the same response under PHP.
- Keep `APP_KEY` and session settings in `.env`; the server reads them at start.
- Measured results are in `BENCHMARK_REPORT.md` section 6. Do not quote other numbers.
