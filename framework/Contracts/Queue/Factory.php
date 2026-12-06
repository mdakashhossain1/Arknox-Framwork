<?php

namespace Arknox\Contracts\Queue;

interface Factory
{
    /**
     * Resolve a queue connection instance.
     *
     * @param  string|null  $name
     * @return \Arknox\Contracts\Queue\Queue
     */
    public function connection($name = null);
}
