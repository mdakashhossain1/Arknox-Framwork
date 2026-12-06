<?php

namespace Arknox\Auth\Events;

use Arknox\Http\Request;

class Lockout
{
    /**
     * The throttled request.
     *
     * @var \Arknox\Http\Request
     */
    public $request;

    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Http\Request  $request
     */
    public function __construct(Request $request)
    {
        $this->request = $request;
    }
}
