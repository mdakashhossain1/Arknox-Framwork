<?php

namespace Arknox\Contracts\Cache;

interface Factory
{
    /**
     * Get a cache store instance by name.
     *
     * @param  string|null  $name
     * @return \Arknox\Contracts\Cache\Repository
     */
    public function store($name = null);
}
