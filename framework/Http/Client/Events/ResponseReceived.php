<?php

namespace Arknox\Http\Client\Events;

use Arknox\Http\Client\Request;
use Arknox\Http\Client\Response;

class ResponseReceived
{
    /**
     * The request instance.
     *
     * @var \Arknox\Http\Client\Request
     */
    public $request;

    /**
     * The response instance.
     *
     * @var \Arknox\Http\Client\Response
     */
    public $response;

    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Http\Client\Request  $request
     * @param  \Arknox\Http\Client\Response  $response
     */
    public function __construct(Request $request, Response $response)
    {
        $this->request = $request;
        $this->response = $response;
    }
}
