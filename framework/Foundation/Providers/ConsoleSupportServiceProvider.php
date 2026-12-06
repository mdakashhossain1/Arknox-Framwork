<?php

namespace Arknox\Foundation\Providers;

use Arknox\Contracts\Support\DeferrableProvider;
use Arknox\Database\MigrationServiceProvider;
use Arknox\Support\AggregateServiceProvider;

class ConsoleSupportServiceProvider extends AggregateServiceProvider implements DeferrableProvider
{
    /**
     * The provider class names.
     *
     * @var string[]
     */
    protected $providers = [
        ArtisanServiceProvider::class,
        MigrationServiceProvider::class,
        ComposerServiceProvider::class,
    ];
}
