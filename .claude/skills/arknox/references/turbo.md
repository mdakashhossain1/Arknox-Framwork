# Turbo server

`php arknox serve --turbo` (same as `php arknox serve:turbo`) boots the application once and keeps it in memory. Each request still runs through the full HTTP kernel: middleware, sessions, routing, controllers, Eloquent and Blade.

## Options

```bash
php arknox serve --turbo                             # 1 worker on 127.0.0.1:8000
php arknox serve --turbo --workers=auto              # one worker per CPU core
php arknox serve:turbo --host=0.0.0.0 --port=9000 --workers=8 --max-requests=50000
php arknox serve:turbo --no-jit                      # do not enable OPcache + JIT for the workers
```

| Option | Meaning |
| :--- | :--- |
| `--workers=N` / `auto` | Number of worker processes. Each worker is a separate PHP process using one CPU core. |
| `--max-requests=N` | Restart a worker after N requests (guards against slow memory growth). The supervisor respawns it. |
| `--no-jit` | By default the workers are started with OPcache and the tracing JIT if the PHP install has OPcache. |
| `ARKNOX_SERVER_HOST`, `ARKNOX_SERVER_PORT` | `.env` defaults for host and port. |

How the workers share the port:

- **Linux:** every worker binds the same port with `SO_REUSEPORT` and the kernel balances connections.
- **Windows and macOS:** the supervisor listens on the port and forwards each connection to a worker on a private loopback port.
- If the supervisor stops, every worker exits.

## Measured effect

See `BENCHMARK_REPORT.md` for the full method. Summary on a 6-core / 12-thread machine: one turbo worker handles about 4x to 5.6x the requests of Laravel on `php -S`; `--workers=auto` multiplies that by the number of cores for CPU-bound routes. Shared resources (SQLite writes, file sessions on Windows) do not scale with workers.

## Rules for code running under turbo

1. Per-request data must not live in static properties, singletons or global variables.
2. Use `scoped` bindings for request-specific services:

   ```php
   $this->app->scoped(CurrentTeam::class, fn ($app) => new CurrentTeam($app['request']->user()));
   ```

3. Do not resolve `request()`, `auth()->user()` or the session in the constructor of a singleton. Inject them into the method that needs them.
4. Never call `exit()`, `die()` or `dd()`. They kill the worker. Use exceptions, responses, `dump()` or `logger()`.
5. Do not change config at runtime unless you restore it in a `finally` block.
6. Do not write to the output buffer directly (`echo`, `print`, `header()`, `setcookie()`); return responses.
7. Do not read superglobals (`$_GET`, `$_POST`, `$_SERVER`, `$_COOKIE`); use the `Request`.
8. Close or reuse external connections deliberately; a client created in a singleton lives for the life of the worker.

What turbo resets after every request: auth guards, session drivers and the session store, queued cookies, the translator locale, the database query log and record-modification state, log context, scoped instances, and the `session`/`auth` facade caches.

## Not supported yet

- Multipart file uploads (`multipart/form-data`). Route upload endpoints through PHP-FPM or a separate host.
- Streamed responses are sent in one piece after they finish.
- TLS: terminate HTTPS at Nginx, Caddy or a load balancer in front of turbo.
- Reload on code change: restart the server after deploying.

## Production setup

1. `php arknox optimize`.
2. Run `php arknox serve:turbo --host=127.0.0.1 --port=8000 --workers=auto --max-requests=50000` under a process supervisor (systemd, Supervisor, NSSM on Windows).
3. Put Nginx or Caddy in front for HTTPS, compression and static file caching, proxying to `127.0.0.1:8000`.
4. Use Redis for sessions and cache when running several workers.
