<?php

declare(strict_types=1);

namespace Arknox\Foundation\Providers;

use Arknox\Compatibility\Console\UpgradeCheckCommand;
use Arknox\Compatibility\Console\UpgradeFixCommand;
use Arknox\Contracts\Http\Kernel;
use Arknox\Http\Middleware\SetSecurityHeaders;
use Arknox\Modules\Console\ModuleMakeCommand;
use Arknox\Modules\ModuleServiceProvider;
use Arknox\Native\Console\BuildNativeCommand;
use Arknox\Native\Server\Console\BuildServerCommand;
use Arknox\Native\Server\Console\ServeNativeCommand;
use Arknox\Native\Server\Console\StartCommand;
use Arknox\Seo\SeoServiceProvider;
use Arknox\Server\Console\TurboServeCommand;
use Arknox\Support\AggregateServiceProvider;

class ArknoxServiceProvider extends AggregateServiceProvider
{
    protected $providers = [
        ModuleServiceProvider::class,
        SeoServiceProvider::class,
    ];

    public function boot(): void
    {
        $addSecurityHeaders = fn (Kernel $kernel) => $kernel->appendMiddlewareToGroup('web', SetSecurityHeaders::class);
        if ($this->app->resolved(Kernel::class)) {
            $addSecurityHeaders($this->app->make(Kernel::class));
        }
        $this->app->afterResolving(Kernel::class, $addSecurityHeaders);

        if ($this->app->runningInConsole()) {
            $this->commands([
                BuildNativeCommand::class,
                BuildServerCommand::class,
                ModuleMakeCommand::class,
                ServeNativeCommand::class,
                StartCommand::class,
                TurboServeCommand::class,
                UpgradeCheckCommand::class,
                UpgradeFixCommand::class,
            ]);
        }
    }
}
