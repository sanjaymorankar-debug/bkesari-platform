<?php

namespace App\Support;

use Illuminate\Support\Facades\Hash;

/**
 * Checks a password against an account that may not exist. Without an account
 * it does the same work on a hash nobody has a password for, so how long the
 * answer takes does not tell which names exist.
 */
final class PasswordCheck
{
    /** The salt and digest of no known password. Any valid ones cost the same to check. */
    private const NOBODY = 'uuuuuuuuuuuuuuuuuuuuuuKq0tXv4mZ1cWn8yRb6sLd3fGh5jPa7e';

    public static function matches(string $password, ?string $hash): bool
    {
        // At the cost new passwords get. Never Hash::make(): that is the work of a second check.
        $decoy = sprintf('$2y$%02d$%s', (int) config('hashing.bcrypt.rounds', 12), self::NOBODY);

        return Hash::check($password, $hash ?? $decoy) && $hash !== null;
    }
}
