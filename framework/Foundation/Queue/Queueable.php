<?php

namespace Arknox\Foundation\Queue;

use Arknox\Bus\Queueable as QueueableByBus;
use Arknox\Foundation\Bus\Dispatchable;
use Arknox\Queue\InteractsWithQueue;
use Arknox\Queue\SerializesModels;

trait Queueable
{
    use Dispatchable, InteractsWithQueue, QueueableByBus, SerializesModels;
}
