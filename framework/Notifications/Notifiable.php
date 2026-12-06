<?php

namespace Arknox\Notifications;

trait Notifiable
{
    use HasDatabaseNotifications, RoutesNotifications;
}
