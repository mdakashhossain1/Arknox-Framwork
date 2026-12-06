<?php

namespace Arknox\JsonSchema\Rules;

use Closure;
use Arknox\Contracts\Validation\ValidationRule;

class MatchesEnum implements ValidationRule
{
    /**
     * Create a new rule instance.
     *
     * @param  array<int, mixed>  $values
     */
    public function __construct(protected array $values)
    {
    }

    /**
     * Run the validation rule.
     *
     * @param  \Closure(string, ?string=): \Arknox\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! in_array($value, $this->values)) {
            $fail('validation.in')->translate();
        }
    }
}
