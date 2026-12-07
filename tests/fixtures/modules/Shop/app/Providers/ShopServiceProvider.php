<?php

namespace Modules\Shop\Providers;

use Arknox\Support\ServiceProvider;

class ShopServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('shop.registered', true);
    }
}
