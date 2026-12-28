<?php

namespace App\Rules;

use App\Support\BuiltinAdmins;
use App\Support\StudentLogins;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses an address on the built-in administrators' domain (anything ending
 * in "@builtin.bkesari.com"), however it is typed (D-036): those addresses
 * belong to smorankar and sonalimorankar, who sign in only with their username.
 * Also one on the students' user name domain, which receives no mail
 * (App\Support\StudentLogins).
 */
class NotReservedEmail implements ValidationRule
{
    public const DOMAIN = BuiltinAdmins::EMAIL_DOMAIN;

    public static function isReserved(?string $email): bool
    {
        return BuiltinAdmins::isReservedEmail($email) || StudentLogins::isStudentAddress($email);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && self::isReserved($value)) {
            $fail(__('This email address is reserved.'));
        }
    }
}
