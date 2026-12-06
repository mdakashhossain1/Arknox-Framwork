<?php

namespace Arknox\Routing\Matching;

use Arknox\Http\Request;
use Arknox\Routing\Route;

interface ValidatorInterface
{
    /**
     * Validate a given rule against a route and request.
     *
     * @param  \Arknox\Routing\Route  $route
     * @param  \Arknox\Http\Request  $request
     * @return bool
     */
    public function matches(Route $route, Request $request);
}
