<?php

namespace Arknox\Contracts\Mail;

interface Attachable
{
    /**
     * Get an attachment instance for this entity.
     *
     * @return \Arknox\Mail\Attachment
     */
    public function toMailAttachment();
}
