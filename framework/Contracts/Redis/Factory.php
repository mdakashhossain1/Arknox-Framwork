<?php

namespace Arknox\Contracts\Redis;

interface Factory
{
    /**
     * Get a Redis connection by name.
     *
     * @param  \UnitEnum|string|null  $name
     * @return \Arknox\Redis\Connections\Connection
     */
    public function connection($name = null);
}
