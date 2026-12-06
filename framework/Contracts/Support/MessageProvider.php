<?php

namespace Arknox\Contracts\Support;

interface MessageProvider
{
    /**
     * Get the messages for the instance.
     *
     * @return \Arknox\Contracts\Support\MessageBag
     */
    public function getMessageBag();
}
