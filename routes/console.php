<?php

use Arknox\Foundation\Inspiring;
use Arknox\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
