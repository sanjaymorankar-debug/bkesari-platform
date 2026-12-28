<?php

namespace App\Support;

use App\Models\ClassEnrolment;
use App\Models\StudentSchoolRelationship;
use App\Models\User;
use App\Services\ExamAccessService;

/**
 * Which of the five looks somebody gets: colours, type size, menu and home
 * screen. A six-year-old and a principal do not need the same page.
 *
 * It follows the class the school put the student in, then the class on their
 * school link, then their age. It decides only how things look, never what
 * anyone may open.
 */
final class Look
{
    public const LITTLE = 'little';      // up to Std 3

    public const EXPLORER = 'explorer';  // Std 4 to 7

    public const TEEN = 'teen';          // Std 8 to 12

    public const FAMILY = 'family';      // parents

    public const WORK = 'work';          // teachers and school offices

    /** The roles that have a look of their own; everybody else keeps Education's own. */
    private const ROLES = ['parent', 'student', 'teacher', 'school_admin'];

    private const SESSION = 'edu.home';

    /**
     * The home somebody is working from. A teacher who is also a parent has
     * two: the menu follows the one they opened last.
     */
    public static function role(User $user): ?string
    {
        foreach (self::ROLES as $role) {
            if (request()->routeIs('dashboard.'.($role === 'school_admin' ? 'school' : $role)) && $user->hasRole($role)) {
                session([self::SESSION => $role]);

                return $role;
            }
        }

        $last = session(self::SESSION);

        if (in_array($last, self::ROLES, true) && $user->hasRole($last)) {
            return $last;
        }

        // The same order as DashboardController.
        return collect(self::ROLES)->first(fn (string $role): bool => $user->hasRole($role));
    }

    public static function forRole(User $user, ?string $role): ?string
    {
        return match ($role) {
            'parent' => self::FAMILY,
            'teacher', 'school_admin' => self::WORK,
            'student' => self::forStudent($user),
            default => null,
        };
    }

    public static function forStudent(User $student): string
    {
        $class = ClassEnrolment::where('student_user_id', $student->id)->whereNull('ended_on')->latest('id')->first()?->schoolClass?->name
            ?? StudentSchoolRelationship::where('user_id', $student->id)->where('status', 'verified')->whereNotNull('class_grade')->latest('id')->value('class_grade');

        return self::forClass($class) ?? self::forAge($student->studentProfile?->date_of_birth?->age);
    }

    /** Null when the name says nothing about the standard. */
    public static function forClass(?string $class): ?string
    {
        if (preg_match('/nursery|k\.?g\b|play|balwadi|anganwadi/i', (string) $class) === 1) {
            return self::LITTLE;
        }

        $standard = ExamAccessService::standardFrom($class);

        return match (true) {
            $standard === null => null,
            $standard <= 3 => self::LITTLE,
            $standard <= 7 => self::EXPLORER,
            default => self::TEEN,
        };
    }

    private static function forAge(?int $age): string
    {
        return match (true) {
            $age === null => self::TEEN,
            $age <= 8 => self::LITTLE,
            $age <= 12 => self::EXPLORER,
            default => self::TEEN,
        };
    }
}
