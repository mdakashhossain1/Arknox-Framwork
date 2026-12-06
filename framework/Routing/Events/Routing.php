<?php

namespace Arknox\Routing\Events;

class Routing
{
    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Http\Request  $request  The request instance.
     */
    public function __construct(
        public $request,
    ) {
    }
}
