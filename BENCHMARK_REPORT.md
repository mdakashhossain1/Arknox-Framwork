# Arknox vs Laravel 12: Benchmark Report

All numbers below were measured on one machine, with both frameworks configured the same way.

## Summary

| Question | Answer |
| :--- | :--- |
| Is Arknox faster than Laravel 12? | **Yes, with `serve --turbo`: 4.1x to 5.6x** with Laravel's default database sessions, **2.6x to 4.3x** for stateless API routes. |
| Is it faster on PHP-FPM or `php -S`? | **No.** Same request path, same speed (within run-to-run noise). |
| Against Laravel on a multi-threaded server? | **2.4x to 7.8x** (+141% to +682%) with `--workers=auto` against Laravel on Apache with 64 threads, at 16 concurrent connections. |
| Does it use more than one core? | **Yes, with `--workers`.** 8 workers handled 4.5x to 4.6x the requests of 1 worker on 6 cores (10,328 req/s on the health page). |
| Is the turbo server stable? | **Yes.** 21,000 requests at concurrency 8: 0 failures, memory flat at about 73 MB. |
| How fast is compiled code? | **12x to 34x** faster than PHP, **1x to 10.7x** faster than PHP with JIT, depending on the workload. |
| How much memory does a compiled program use? | **2.4 to 2.7 MB**, against 21 to 27 MB for the same program in PHP. |

## Environment

- Windows 10, 12 logical CPUs, PHP 8.2.12, OPcache on for every server (JIT off unless stated), SQLite in WAL mode (`synchronous=normal`).
- Apache Bench (`ab`), 100 warm-up requests, then 2,000 measured requests per row at concurrency 1.
- **Laravel 12.75.0:** the official `laravel/laravel` skeleton served by `php -S` (what `php artisan serve` uses).
- **Arknox on `php -S`:** the same server, so it measures framework overhead only.
- **Arknox `serve --turbo`:** the app boots once and stays in memory; each request still runs the full HTTP kernel, middleware, sessions and Eloquent.
- Both apps: identical routes, views and data (100 users), `APP_ENV=production`, `APP_DEBUG=false`, config/route/view caches built with `optimize`.

## 1. Default configuration (database sessions, full `web` middleware)

| Route | Laravel 12 | Arknox `php -S` | Arknox `--turbo` | Speedup | Turbo + keep-alive | Speedup |
| :--- | ---: | ---: | ---: | ---: | ---: | ---: |
| `/bench/json` | 177.9 req/s | 164.0 req/s | **784.8 req/s** | **4.41x** (+341%) | **1,001.1 req/s** | **5.63x** (+463%) |
| `/bench/db` | 152.8 req/s | 142.8 req/s | **627.9 req/s** | **4.11x** (+311%) | **773.1 req/s** | **5.06x** (+406%) |
| `/bench/view` | 164.3 req/s | 156.2 req/s | **677.6 req/s** | **4.12x** (+312%) | **850.0 req/s** | **5.17x** (+417%) |

## 2. Stateless configuration (`SESSION_DRIVER=array`)

| Route | Laravel 12 | Arknox `php -S` | Arknox `--turbo` | Speedup | Turbo + keep-alive | Speedup |
| :--- | ---: | ---: | ---: | ---: | ---: | ---: |
| `/bench/json` | 358.2 req/s | 379.9 req/s | **1,024.9 req/s** | **2.86x** (+186%) | **1,366.8 req/s** | **3.82x** (+282%) |
| `/bench/db` | 224.9 req/s | 208.8 req/s | **752.2 req/s** | **3.34x** (+234%) | **962.1 req/s** | **4.28x** (+328%) |
| `/bench/view` | 328.1 req/s | 343.3 req/s | **856.2 req/s** | **2.61x** (+161%) | **1,103.7 req/s** | **3.36x** (+236%) |

## 3. Memory and stability

| Metric | Laravel 12 | Arknox `php -S` | Arknox `--turbo` |
| :--- | ---: | ---: | ---: |
| Server working set after the run | 52.4 MB | 51.0 MB | 72.4 MB |
| 21,000-request soak at concurrency 8 | n/a | n/a | 0 failed, memory flat at ~73 MB |

Turbo uses more memory than a single `php -S` request because it is one long-lived process holding the booted application; it does not grow with traffic.

## 4. Native compiler (`php arknox build:native`)

CPU-bound functions compiled to a DLL and called from PHP through FFI, against the same function in PHP:

| Workload | Rust backend vs PHP | vs PHP + JIT | Pure-PHP x64 backend vs PHP | vs PHP + JIT |
| :--- | ---: | ---: | ---: | ---: |
| `fib(32)` (recursion) | **34x** | **10.7x** | **16x** | **5.4x** |
| `collatz` (branches, arithmetic) | **23x** | 1.1x | **20x** | 1.0x |
| `countPrimes` (loops, modulo) | **12x** | 1.3x | **10x** | 1.1x |

| Standalone program | File size | Peak RAM |
| :--- | ---: | ---: |
| Compiled with the x64 backend | 4 to 5 KB | 2.4 to 2.7 MB |
| Compiled with the Rust backend | ~120 KB | 3.2 MB |
| Same program run by PHP | n/a | 21 to 27 MB |

## 5. Multi-worker turbo, JIT and Laravel on Apache (v12.75.1)

Same machine (6 cores, 12 threads), Apache Bench at **concurrency 16** with keep-alive. OPcache and the tracing JIT are on for every server, including Laravel.

**Against Laravel on Apache** (mod_php, 64 threads, the multi-core way to serve Laravel on Windows). Default database sessions:

| Route | Laravel `php -S` | Laravel on Apache | Arknox, 1 worker | Arknox, `--workers=auto` | auto vs Apache |
| :--- | ---: | ---: | ---: | ---: | ---: |
| `/bench/json` | 173 req/s | 240 req/s | 1,201 req/s | **1,877 req/s** | **7.8x** (+682%) |
| `/bench/db` | 102 req/s | 245 req/s | 840 req/s | **1,665 req/s** | **6.8x** (+580%) |
| `/bench/view` | 153 req/s | 268 req/s | 881 req/s | **1,603 req/s** | **6.0x** (+498%) |

Array sessions (what Redis sessions behave like in production):

| Route | Laravel `php -S` | Laravel on Apache | Arknox, 1 worker | Arknox, `--workers=auto` | auto vs Apache |
| :--- | ---: | ---: | ---: | ---: | ---: |
| `/bench/json` | 397 req/s | 2,128 req/s | 1,710 req/s | **5,120 req/s** | **2.4x** (+141%) |
| `/bench/db` | 237 req/s | 925 req/s | 1,058 req/s | **6,809 req/s** | **7.4x** (+636%) |
| `/bench/view` | 361 req/s | 2,023 req/s | 1,180 req/s | **7,561 req/s** | **3.7x** (+274%) |

Against Laravel on `php -S`, `--workers=auto` serves 10x to 29x the requests. No request failed in any run. With array sessions a single turbo worker is slower than Apache on the JSON and Blade routes, because Apache uses every core; run turbo with `--workers=auto` in production.

**Scaling with `--workers`** (8 workers on 6 physical cores, load generator on the same machine):

| Route | 1 worker, JIT off | 1 worker, JIT on | 8 workers, JIT on | 8 workers vs 1 worker |
| :--- | ---: | ---: | ---: | ---: |
| `/up` (health page) | 1,739 req/s | 2,314 req/s | **10,328 req/s** | **4.5x** |
| `/` (22 KB Blade page, array sessions) | n/a | 804 req/s | **3,718 req/s** | **4.6x** |

- **JIT** (now on by default for turbo workers) adds 12% to 34% on its own.
- **Several workers multiply CPU-bound throughput** by roughly the number of physical cores. A single worker already uses all of one core (CPU time equals wall time).
- **Shared storage does not scale with workers.** With 8 workers, the `/` page reached 3,718 req/s with array sessions, 3,050 with cookie sessions, 1,840 to 2,066 with SQLite database sessions (SQLite allows one writer at a time) and 613 with file sessions on Windows. Use Redis or cookie sessions in production with several workers.
- **Database sessions now skip unchanged writes:** a returning visitor whose session data did not change costs one `SELECT` instead of a `SELECT` plus an `UPDATE` (the row is still refreshed at least once a minute).
- Each turbo worker uses about 48 MB of private memory.

## 6. Native server against Laravel Rust (v12.76.0)

`php arknox serve --native --workers=2` against the `laravel-rust` 0.2.0 skeleton (release build), same machine and routes as above. Both use SQLite in WAL mode with `synchronous=normal`. Load generator: `oha` 1.17.0, 16 connections, 3,000 warm-up requests, then 60,000 measured requests per route. No request failed.

| Route | Laravel Rust | Arknox Native | Speedup |
| :--- | ---: | ---: | ---: |
| JSON response, database sessions | 4,162 req/s | **17,281 req/s** | **4.2x** |
| Eloquent query, database sessions | 2,862 req/s | **13,605 req/s** | **4.8x** |
| Blade view, database sessions | 3,685 req/s | **14,292 req/s** | **3.9x** |
| JSON response, cookie sessions | 100,741 req/s | **117,357 req/s** | **1.17x** |
| Eloquent query, cookie sessions | 28,417 req/s | **103,096 req/s** | **3.6x** |
| Blade view, cookie sessions | 76,145 req/s | **106,304 req/s** | **1.4x** |

| Route | Laravel Rust p99 | Arknox Native p99 |
| :--- | ---: | ---: |
| JSON, database sessions | 37.72 ms | 20.33 ms |
| JSON, cookie sessions | 0.30 ms | 0.25 ms |

- Response bodies and headers were compared with the PHP turbo server byte for byte; only the per-session CSRF token differs.
- A session created by the native server is read by PHP and the reverse.
- Database sessions: the native server batches the writes of concurrent requests into one transaction (group commit). Each response is sent only after its row is committed.
- The constant JSON route is serialized at build time. The query and view routes run the query and render the template on every request.
- A first run without group commit gave 2,176 to 2,327 req/s with database sessions, below Laravel Rust.

## 7. API CRUD: controllers, FormRequests and Eloquent against Laravel Rust

A JSON API over a `posts` table (2,000 rows, joined to `users` for `show`) with the same logic in both apps: paginated list, show, update, create, delete, a 422 validation failure and a CPU-heavy report route. `oha` 1.17.0, 16 connections, 10 s per route after a 2 s warm-up, SQLite in WAL mode, `APP_DEBUG=false`. Every Arknox response was compared byte for byte with PHP turbo; the only differences are the `Date` header and `Content-Length: 0` on 204 responses.

| Route | Laravel Rust | Arknox turbo (PHP) | Arknox native, closures | Arknox native, controllers + FormRequest | Arknox native, Eloquent + route model binding |
| :--- | ---: | ---: | ---: | ---: | ---: |
| show | 31,691 | 9,493 | 110,230 | 113,094 | 99,079 |
| list | 22,546 | 10,395 | 75,553 | 97,638 | 71,712 |
| update | 11,578 | 2,985 | 86,087 | 83,815 | 98,376 |
| create | 7,957 | 1,870 | 48,017 | 44,651 | 46,457 |
| delete | 17,125 | 3,420 | 99,921 | 101,494 | 108,092 |
| invalid (422) | 106,618 | 10,218 | 124,170 | 123,947 | 110,212 |
| report (CPU) | 478 | 653 | 948 | | |

All figures are req/s. The Eloquent `delete` run mostly hit already-deleted ids, so most of its responses are the native 404.

- **Routes the native server compiles are 3x to 12x faster than Laravel Rust; routes that stay on PHP are 55% to 90% slower than it.** `php arknox build:server` lists every route with the reason it stays on PHP.
- The native server compiles closures and controller actions, FormRequests whose `authorize()` returns `true` and whose `rules()` are constant (`required`, `nullable`, `sometimes`, `bail`, `string`, `integer`, `numeric`, `boolean`, `array`, `min`, `max`), `DB::table()` chains, Eloquent queries, implicit route model binding, `Model::create()`, `$model->update()` and `$model->delete()`.
- Models with events, observers, global scopes other than soft deletes, accessors, mutators, `$appends` or eager loading stay on PHP, and so do MySQL and PostgreSQL: native database access is SQLite only.
- A request that needs PHP (an exception, a non-JSON validation error, an unsupported value) is answered by PHP before anything is written. Set `ARKNOX_NATIVE_TRACE=1` to log why.
- Laravel Octane was not measured.

## What the numbers mean

- **The speedup comes from not booting the framework on every request.** That boot is the largest cost of a PHP request, and turbo pays it once.
- **Session storage is the main remaining cost.** Database and file sessions write on every request; Redis, or `array` for APIs, raises throughput further.
- **Keep-alive adds another 20 to 30%** by reusing TCP connections, as a reverse proxy does in production.
- **The compiler is for hot CPU-bound functions** (pricing, scoring, parsing, simulations). Database- or network-bound code does not get faster from it. With JIT enabled, simple loops are already close to native speed; recursion still gains 5x to 10x.

## Reproduce

Add the benchmark routes to `routes/web.php` in both apps:

```php
use App\Models\User;
use Arknox\Support\Facades\Route;   // Illuminate\Support\Facades\Route in Laravel

Route::get('/bench/json', fn () => ['hello' => 'world', 'n' => 42]);
Route::get('/bench/db', fn () => [
    'count' => User::count(),
    'users' => User::orderBy('id')->limit(10)->get(['id', 'name', 'email']),
]);
Route::view('/bench/view', 'bench', ['items' => range(1, 50)]);
```

`resources/views/bench.blade.php`:

```blade
<ul>
@foreach ($items as $item)
    <li class="{{ $loop->even ? 'even' : 'odd' }}">Item {{ $item }} {{ str_repeat('x', $item % 7) }}</li>
@endforeach
</ul>
<form method="POST">@csrf</form>
```

Seed 100 users, then:

```bash
php arknox optimize                                   # php artisan optimize in Laravel
php arknox serve --turbo --port=9003                  # Arknox turbo
php arknox serve --port=9002                          # Arknox on php -S (php artisan serve in Laravel)

ab -n 100 -c 1 http://127.0.0.1:9003/bench/json       # warm-up
ab -n 2000 -c 1 http://127.0.0.1:9003/bench/json      # measured
ab -n 2000 -c 1 -k http://127.0.0.1:9003/bench/json   # with keep-alive
ab -n 21000 -c 8 http://127.0.0.1:9003/bench/json     # soak test
```
