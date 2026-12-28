<?php

namespace App\Support;

use App\Models\ParentSchoolRelationship;
use App\Models\User;

/**
 * Takes the submitter's own details out of what they write in a complaint:
 * their name, their children's names, phone numbers and email addresses. People
 * sign a letter without thinking, and one name in the text undoes the rest of
 * the anonymity. It cannot catch everything, and the form says so.
 */
final class PersonalDetails
{
    /** Shorter parts of a name are left: "Om" or "Jo" would take ordinary words out. */
    private const SHORTEST = 3;

    public static function removeFrom(string $text, User $submitter): string
    {
        $children = User::whereIn('id', ParentSchoolRelationship::where('user_id', $submitter->id)->whereNotNull('student_user_id')->select('student_user_id'))->pluck('name');

        $text = preg_replace('/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/u', '[email removed]', $text) ?? $text;
        $text = preg_replace('/(?<!\d)(?:\+?91[\s-]?)?[6-9](?:[\s-]?\d){9}(?!\d)/', '[phone number removed]', $text) ?? $text;

        foreach (collect([$submitter->name])->concat($children)->filter() as $name) {
            $parts = array_filter(preg_split('/\s+/u', trim($name)) ?: [], fn (string $p): bool => mb_strlen($p) >= self::SHORTEST);
            // The whole name first, so it becomes one mark and not two.
            usort($parts, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

            foreach ([trim($name), ...$parts] as $part) {
                $text = preg_replace('/(?<![\p{L}\p{M}])'.preg_quote($part, '/').'(?![\p{L}\p{M}])/iu', '[name removed]', $text) ?? $text;
            }
        }

        return $text;
    }
}
