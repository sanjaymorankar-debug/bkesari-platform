<?php

namespace App\Rules;

use App\Support\Aadhaar;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class NoAadhaar implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && Aadhaar::appearsIn($value)) {
            $fail('This looks like an Aadhaar number. Education does not store Aadhaar numbers, so take it out.');
        }
    }
}
