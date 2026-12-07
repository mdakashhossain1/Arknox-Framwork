<?php

use Arknox\Support\Facades\Route;
use Modules\Shop\Http\Controllers\ShopController;

Route::get('/shop', [ShopController::class, 'index']);
