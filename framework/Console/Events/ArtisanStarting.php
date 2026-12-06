<?php

namespace Arknox\Console\Events;

use Arknox\Console\Application;

class ArtisanStarting
{
    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Console\Application  $artisan  The Artisan application instance.
     */
    public function __construct(
        public Application $artisan,
    ) {
    }
}
