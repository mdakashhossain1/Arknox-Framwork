<?php

namespace Modules\Shop\Http\Controllers;

use Arknox\View\View;

class ShopController
{
    public function index(): View
    {
        return view('shop::index', ['title' => config('shop.title')]);
    }
}
