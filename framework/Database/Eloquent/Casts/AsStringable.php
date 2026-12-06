<?php

namespace Arknox\Database\Eloquent\Casts;

use Arknox\Contracts\Database\Eloquent\Castable;
use Arknox\Contracts\Database\Eloquent\CastsAttributes;
use Arknox\Support\Stringable;

class AsStringable implements Castable
{
    /**
     * Get the caster class to use when casting from / to this cast target.
     *
     * @param  array  $arguments
     * @return \Arknox\Contracts\Database\Eloquent\CastsAttributes<\Arknox\Support\Stringable, string|\Stringable>
     */
    public static function castUsing(array $arguments)
    {
        return new class implements CastsAttributes
        {
            public function get($model, $key, $value, $attributes)
            {
                return isset($value) ? new Stringable($value) : null;
            }

            public function set($model, $key, $value, $attributes)
            {
                return isset($value) ? (string) $value : null;
            }
        };
    }
}
