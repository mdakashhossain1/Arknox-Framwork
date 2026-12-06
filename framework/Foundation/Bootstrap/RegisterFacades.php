<?php

namespace Arknox\Foundation\Bootstrap;

use Arknox\Contracts\Foundation\Application;
use Arknox\Foundation\AliasLoader;
use Arknox\Foundation\PackageManifest;
use Arknox\Support\Facades\Facade;

class RegisterFacades
{
    /**
     * Bootstrap the given application.
     *
     * @param  \Arknox\Contracts\Foundation\Application  $app
     * @return void
     */
    public function bootstrap(Application $app)
    {
        Facade::clearResolvedInstances();

        Facade::setFacadeApplication($app);

        AliasLoader::getInstance(array_merge(
            $app->make('config')->get('app.aliases', []),
            $app->make(PackageManifest::class)->aliases()
        ))->register();
    }
}
