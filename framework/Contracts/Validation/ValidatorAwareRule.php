<?php

namespace Arknox\Contracts\Validation;

use Arknox\Validation\Validator;

interface ValidatorAwareRule
{
    /**
     * Set the current validator.
     *
     * @param  \Arknox\Validation\Validator  $validator
     * @return $this
     */
    public function setValidator(Validator $validator);
}
