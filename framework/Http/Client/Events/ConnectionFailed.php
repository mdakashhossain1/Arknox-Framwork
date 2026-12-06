<?php

namespace Arknox\Http\Client\Events;

use Arknox\Http\Client\ConnectionException;
use Arknox\Http\Client\Request;

class ConnectionFailed
{
    /**
     * The request instance.
     *
     * @var \Arknox\Http\Client\Request
     */
    public $request;

    /**
     * The exception instance.
     *
     * @var \Arknox\Http\Client\ConnectionException
     */
    public $exception;

    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Http\Client\Request  $request
     * @param  \Arknox\Http\Client\ConnectionException  $exception
     */
    public function __construct(Request $request, ConnectionException $exception)
    {
        $this->request = $request;
        $this->exception = $exception;
    }
}
