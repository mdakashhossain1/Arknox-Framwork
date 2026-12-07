# Modules

Modules are part of the framework (`Arknox\Modules`). Do not install `nwidart/laravel-modules` or any other module package.

## When to use a module

Use one when the user asks for a modular codebase, or when a feature area (Blog, Billing, Inventory) should own its controllers, models, routes, views, migrations and tests in one folder. Small apps can keep everything in `app/`. Both styles work side by side.

## Layout

Every folder in `modules/` that contains `module.json` is a module. The folder name must be StudlyCase and is the module name.

```text
modules/Blog/
  module.json                 {"name": "Blog", "enabled": true}
  app/                        namespace Modules\Blog\
    Http/Controllers/
    Http/Requests/
    Models/
    Policies/
    Providers/BlogServiceProvider.php   registered automatically if it exists
    Console/Commands/                   registered automatically
  config/config.php           config('blog.key')
  config/limits.php           config('blog.limits.key')
  database/migrations/        picked up by php arknox migrate
  database/factories/         namespace Modules\Blog\Database\Factories\
  database/seeders/           namespace Modules\Blog\Database\Seeders\
  lang/en/messages.php        __('blog::messages.key')
  resources/views/            view('blog::posts.index'), @include('blog::partials.x')
  routes/web.php              web middleware group (sessions, CSRF, security headers)
  routes/api.php              api middleware group, /api prefix
  tests/Feature/              namespace Modules\Blog\Tests\Feature, extends Tests\TestCase
```

The alias used for views, translations and config is the kebab-case name: `UserProfile` is `user-profile::` and `config('user-profile.key')`.

## Commands

```bash
php arknox make:module Blog                                  # scaffold: provider, controller, routes, view, config, test
php arknox make:model Post --module=Blog -mfs                # model + migration + factory + seeder, all inside the module
php arknox make:controller PostController --module=Blog --resource --model=Post
php arknox make:request StorePostRequest --module=Blog
php arknox make:policy PostPolicy --module=Blog --model=Post
php arknox make:migration add_slug_to_posts --module=Blog
php arknox make:test PostTest --module=Blog
```

Every `make:*` class generator accepts `--module`, and passes it on to the commands it calls (so `make:model -mfsc --module=Blog` puts all five files in the module).

## Rules

- Classes autoload automatically; never edit `composer.json` for a module and never run `composer dump-autoload` for one.
- Reference module classes by importing them (`use Modules\Blog\Models\Post;`).
- Models with `HasFactory` find their factory in the module without `newFactory()`. Policies in `Modules\Blog\Policies` are discovered by Laravel's normal policy guessing.
- Disable a module with `"enabled": false` in `module.json`: its classes, routes, views and migrations are no longer loaded.
- Module code follows the same turbo-safety and security rules as `app/` code.
- Module routes work with `route:cache`, and closure routes in them compile to the native server like any other route.
- Change the folder or root namespace with `modules.path` / `modules.namespace` (`php arknox config:publish modules`).
