<?php

namespace Arknox\Contracts\Filesystem;

interface Factory
{
    /**
     * Get a filesystem implementation.
     *
     * @param  \UnitEnum|string|null  $name
     * @return \Arknox\Contracts\Filesystem\Filesystem
     */
    public function disk($name = null);
}
