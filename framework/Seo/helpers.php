<?php

use Arknox\Container\Container;
use Arknox\Seo\SeoManager;

if (! function_exists('seo')) {
    function seo(?array $attributes = null): SeoManager
    {
        $manager = Container::getInstance()->make('seo');

        return $attributes === null ? $manager : $manager->setSeo($attributes);
    }
}

if (! function_exists('seo_meta')) {
    function seo_meta(?array $overrides = null): string
    {
        return seo($overrides)->renderMetaTags();
    }
}

if (! function_exists('seo_slug')) {
    function seo_slug(string $text, string $separator = '-', int $maxLength = 120): string
    {
        return seo()->slugify($text, $separator, $maxLength);
    }
}
