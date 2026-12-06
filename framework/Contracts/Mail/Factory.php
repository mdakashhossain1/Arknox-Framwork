<?php

namespace Arknox\Contracts\Mail;

interface Factory
{
    /**
     * Get a mailer instance by name.
     *
     * @param  string|null  $name
     * @return \Arknox\Contracts\Mail\Mailer
     */
    public function mailer($name = null);
}
