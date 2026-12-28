<?php

namespace App\Support;

use App\Services\EmailSignIn;

/**
 * User names for students whose school made their sign-in and who have no
 * email of their own: "1001.s12" is admission number 1001 at school 12.
 *
 * The account's email column holds the user name on a domain that receives no
 * mail. Nobody signs up with that domain, and no code, reset link or
 * notification is ever sent to it (App\Rules\NotReservedEmail).
 */
final class StudentLogins
{
    public const EMAIL_DOMAIN = 'students.bkesari.com';

    /** The user name as it is stored, or null when $value is not one. */
    public static function username(?string $value): ?string
    {
        $name = EmailSignIn::normalize((string) $value);

        return preg_match('/^[a-z0-9][a-z0-9-]{0,29}\.s\d{1,12}$/', $name) === 1 ? $name : null;
    }

    public static function make(string $admissionNo, int $schoolId): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($admissionNo)) ?? '', '-').'.s'.$schoolId;
    }

    public static function emailFor(string $username): string
    {
        return $username.'@'.self::EMAIL_DOMAIN;
    }

    public static function isStudentAddress(?string $email): bool
    {
        return $email !== null && str_ends_with(EmailSignIn::normalize($email), '@'.self::EMAIL_DOMAIN);
    }

    /** What the student types to sign in. */
    public static function shown(string $email): string
    {
        return self::isStudentAddress($email) ? strstr($email, '@', true) : $email;
    }
}
