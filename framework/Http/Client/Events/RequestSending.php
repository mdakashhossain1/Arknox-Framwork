<?php

namespace Arknox\Http\Client\Events;

use Arknox\Http\Client\Request;

class RequestSending
{
    /**
     * The request instance.
     *
     * @var \Arknox\Http\Client\Request
     */
    public $request;

    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Http\Client\Request  $request
     */
    public function __construct(Request $request)
    {
        $this->request = $request;
    }
}
