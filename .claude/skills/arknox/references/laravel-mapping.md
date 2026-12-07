# Laravel knowledge mapped onto Arknox

Arknox is Laravel 12.75 with the namespace `Illuminate` renamed to `Arknox` and the CLI `artisan` renamed to `arknox`. The Laravel 12 documentation (https://laravel.com/docs/12.x) is the reference for every core feature; translate names with the table below.

## Names

| Laravel | Arknox |
| :--- | :--- |
| `php artisan make:controller` | `php arknox make:controller` |
| `Illuminate\Support\Facades\DB` | `Arknox\Support\Facades\DB` |
| `Illuminate\Database\Eloquent\Model` | `Arknox\Database\Eloquent\Model` |
| `Illuminate\Http\Request` | `Arknox\Http\Request` |
| `Illuminate\Foundation\Http\FormRequest` | `Arknox\Foundation\Http\FormRequest` |
| `Illuminate\Foundation\Testing\RefreshDatabase` | `Arknox\Foundation\Testing\RefreshDatabase` |
| `Illuminate\Foundation\Auth\User` | `Arknox\Foundation\Auth\User` |
| `Illuminate\Support\ServiceProvider` | `Arknox\Support\ServiceProvider` |
| `vendor/laravel/framework/src/Illuminate` | `vendor/arknox/framework` |
| `LARAVEL_START` constant | `ARKNOX_START` constant |

The rule is mechanical: replace the leading `Illuminate\` with `Arknox\`. Class names, method names, helpers (`app()`, `config()`, `route()`, `view()`, `request()`, `now()`...), facades and contracts are otherwise identical.

## Directory layout (Laravel 12 style)

```text
app/
  Http/Controllers/      controllers (base: App\Http\Controllers\Controller)
  Models/                Eloquent models
  Providers/             AppServiceProvider
bootstrap/
  app.php                Application::configure(): withRouting, withMiddleware, withExceptions
  providers.php          application service providers
config/                  app, auth, cache, database, filesystems, logging, mail, queue,
                         services, session, security (Arknox), seo (Arknox)
database/                migrations, factories, seeders
public/index.php         front controller for PHP-FPM / php -S
resources/views/         Blade templates
resources/js, css/       React 19 + Vite entry points
routes/                  web.php, api.php, console.php
tests/                   Feature/ and Unit/ (PHPUnit)
arknox                   CLI entry point
```

There is no `app/Http/Kernel.php`, `app/Console/Kernel.php` or `RouteServiceProvider`. Register middleware aliases, groups and global middleware in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->alias(['team' => EnsureUserBelongsToTeam::class]);
    $middleware->web(append: [TrackLastSeen::class]);
})
```

Scheduled tasks go in `routes/console.php` with `Schedule::command(...)`.

## Packages

- Laravel ecosystem packages (Sanctum, Spatie, Socialite, Horizon-style packages...) install with `composer require` as usual. Their `Illuminate\*` references resolve to Arknox classes and their service providers are auto-discovered from `extra.laravel`.
- Packages that require `laravel/framework` or `illuminate/*` are satisfied because `arknox/framework` declares `replace` for them.
- If a package's install command is `php artisan something:install`, run `php arknox something:install`.
- Tested: `laravel/sanctum`, `spatie/laravel-permission`. For any other package, install it, run `php arknox package:discover` and `php arknox route:list`, and run the test suite before relying on it.

## Version boundaries

- Core: Laravel 12.75. Laravel 13 features are not available.
- PHP: 8.2 minimum. Write PHP 8.2-compatible code unless the project's `composer.json` requires a newer version. Check with `php arknox upgrade:check --target=8.4` before raising the minimum.
