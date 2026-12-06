<?php

namespace Arknox\Contracts\Auth;

interface PasswordBrokerFactory
{
    /**
     * Get a password broker instance by name.
     *
     * @param  string|null  $name
     * @return \Arknox\Contracts\Auth\PasswordBroker
     */
    public function broker($name = null);
}
