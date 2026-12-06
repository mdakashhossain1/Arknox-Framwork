<?php

namespace Arknox\Queue\Events;

class WorkerStopping
{
    /**
     * Create a new event instance.
     *
     * @param  int  $status  The worker exit status.
     * @param  \Arknox\Queue\WorkerOptions|null  $workerOptions  The worker options.
     * @param  \Arknox\Queue\WorkerStopReason|null  $reason  The reason why the worker is stopping.
     */
    public function __construct(
        public $status = 0,
        public $workerOptions = null,
        public $reason = null,
    ) {
    }
}
