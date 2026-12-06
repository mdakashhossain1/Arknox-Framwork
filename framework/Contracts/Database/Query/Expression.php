<?php

namespace Arknox\Contracts\Database\Query;

use Arknox\Database\Grammar;

interface Expression
{
    /**
     * Get the value of the expression.
     *
     * @param  \Arknox\Database\Grammar  $grammar
     * @return string|int|float
     */
    public function getValue(Grammar $grammar);
}
