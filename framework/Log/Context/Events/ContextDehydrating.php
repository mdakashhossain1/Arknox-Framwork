<?php

namespace Arknox\Log\Context\Events;

class ContextDehydrating
{
    /**
     * The context instance.
     *
     * @var \Arknox\Log\Context\Repository
     */
    public $context;

    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Log\Context\Repository  $context
     */
    public function __construct($context)
    {
        $this->context = $context;
    }
}
