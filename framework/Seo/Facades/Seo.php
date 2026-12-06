<?php

declare(strict_types=1);

namespace Arknox\Seo\Facades;

use Arknox\Seo\SeoManager;
use Arknox\Support\Facades\Facade;

/**
 * @mixin SeoManager
 */
class Seo extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'seo';
    }
}
