<?php

namespace Arknox\Foundation\Http\Events;

class RequestHandled
{
    /**
     * The request instance.
     *
     * @var \Arknox\Http\Request
     */
    public $request;

    /**
     * The response instance.
     *
     * @var \Arknox\Http\Response
     */
    public $response;

    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Http\Request  $request
     * @param  \Arknox\Http\Response  $response
     */
    public function __construct($request, $response)
    {
        $this->request = $request;
        $this->response = $response;
    }
}
