<?php

namespace Arknox\Notifications\Events;

use Arknox\Bus\Queueable;
use Arknox\Queue\SerializesModels;

class NotificationSent
{
    use Queueable, SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param  mixed  $notifiable  The notifiable entity who received the notification.
     * @param  \Arknox\Notifications\Notification  $notification  The notification instance.
     * @param  string  $channel  The channel name.
     * @param  mixed  $response  The channel's response.
     */
    public function __construct(
        public $notifiable,
        public $notification,
        public $channel,
        public $response = null,
    ) {
    }
}
