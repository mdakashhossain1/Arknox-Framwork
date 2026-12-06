<?php

namespace Arknox\Contracts\Broadcasting;

interface ShouldBroadcast
{
    /**
     * Get the channels the event should broadcast on.
     *
     * @return \Arknox\Broadcasting\Channel|\Arknox\Broadcasting\Channel[]|string[]|string
     */
    public function broadcastOn();
}
