<?php

namespace Arknox\Bus\Events;

use Arknox\Bus\Batch;

class BatchCanceled
{
    /**
     * Create a new event instance.
     *
     * @param  \Arknox\Bus\Batch  $batch  The batch instance.
     */
    public function __construct(
        public Batch $batch,
    ) {
    }
}
