<?php

namespace Arknox\Queue\Connectors;

interface ConnectorInterface
{
    /**
     * Establish a queue connection.
     *
     * @param  array  $config
     * @return \Arknox\Contracts\Queue\Queue
     */
    public function connect(array $config);
}
