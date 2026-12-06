<?php

namespace Arknox\Routing\Events;

class RouteMatched
{
    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Routing\Route  $route  The route instance.
     * @param  \Arknox\Http\Request  $request  The request instance.
     */
    public function __construct(
        public $route,
        public $request,
    ) {
    }
}
