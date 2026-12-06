<?php

namespace Arknox\Database\Eloquent\Casts;

use Arknox\Contracts\Database\Eloquent\Castable;
use Arknox\Contracts\Database\Eloquent\CastsAttributes;
use Arknox\Support\Uri;

class AsUri implements Castable
{
    /**
     * Get the caster class to use when casting from / to this cast target.
     *
     * @param  array  $arguments
     * @return \Arknox\Contracts\Database\Eloquent\CastsAttributes<\Arknox\Support\Uri, string|Uri>
     */
    public static function castUsing(array $arguments)
    {
        return new class implements CastsAttributes
        {
            public function get($model, $key, $value, $attributes)
            {
                return isset($value) ? new Uri($value) : null;
            }

            public function set($model, $key, $value, $attributes)
            {
                return isset($value) ? (string) $value : null;
            }
        };
    }
}
