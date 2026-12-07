<?php

namespace Modules\Shop\Console\Commands;

use Arknox\Console\Command;

class ShopReportCommand extends Command
{
    protected $signature = 'shop:report';

    public function handle(): void
    {
        $this->line('items: ' . config('shop.limits.items'));
    }
}
