<?php

declare(strict_types=1);

namespace Arknox\Seo;

use Arknox\Contracts\Foundation\Application;
use Arknox\Routing\Route;
use Arknox\Support\Facades\Route as RouteFacade;
use Arknox\Support\ServiceProvider;

class SeoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped('seo', static fn (Application $app) => new SeoManager(
            (array) $app['config']->get('seo', []),
            static fn () => array_values(array_map(
                static fn (Route $route) => '/' . ltrim($route->uri(), '/'),
                array_filter(
                    $app['router']->getRoutes()->getRoutes(),
                    static fn (Route $route) => in_array('GET', $route->methods(), true),
                ),
            )),
            static fn () => $app['url']->to('/'),
        ));

        $this->app->alias('seo', SeoManager::class);
    }

    public function boot(): void
    {
        if (! (bool) $this->app['config']->get('seo.routes', true) || $this->app->routesAreCached()) {
            return;
        }

        $this->app->booted(static function (): void {
            RouteFacade::middleware('web')->group(static function (): void {
                RouteFacade::get('robots.txt', [SeoController::class, 'robots'])->name('seo.robots');
                RouteFacade::get('sitemap.xml', [SeoController::class, 'sitemap'])->name('seo.sitemap');
                RouteFacade::get('llms.txt', [SeoController::class, 'llms'])->name('seo.llms');
                RouteFacade::get('llms-full.txt', [SeoController::class, 'llmsFull'])->name('seo.llms-full');
            });
        });
    }
}
