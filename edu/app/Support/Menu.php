<?php

namespace App\Support;

use App\Models\ClassEnrolment;
use App\Models\ParentSchoolRelationship;
use App\Models\SchoolStaff;
use App\Models\StudentSchoolRelationship;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Services\DevelopmentAccessService;

/**
 * The menu for each look. A phone shows at most four places and "More"; a
 * wide screen shows the same places and what is under More, in groups.
 *
 * Only links are chosen here. Every page checks for itself who may open it.
 */
final class Menu
{
    /** @return array{look: string, main: list<array>, more: array<string, list<array>>}|null null: no look of their own */
    public static function for(User $user, int $unread = 0): ?array
    {
        $role = Look::role($user);
        $look = Look::forRole($user, $role);

        if ($look === null) {
            return null;
        }

        [$main, $more] = match ($role) {
            'student' => self::student($user, $look),
            'parent' => self::parent($user),
            'teacher' => self::teacher($user),
            default => self::office($user),
        };

        $account = [];
        // Someone with a second role here gets to its home from this menu.
        foreach (['parent' => ['dashboard.parent', 'My children', 'users'], 'teacher' => ['dashboard.teacher', 'My lessons', 'book'], 'school_admin' => ['dashboard.school', 'School office', 'school']] as $other => [$route, $label, $icon]) {
            if ($other !== $role && $user->hasRole($other)) {
                $account[] = self::item($label, $route, [], $icon);
            }
        }

        $account[] = self::item('Notifications', 'notifications.index', [], 'bell', ['notifications.*'], $unread);
        $account[] = self::item('Profile', 'profile', [], 'user', ['profile', 'settings.*', 'account.*']);
        $more['Account'] = $account;

        return ['look' => $look, 'main' => $main, 'more' => $more];
    }

    /** The school a student or a parent's child is in a class at, else the first that approved them. */
    public static function schoolFor(User $user, string $role): ?int
    {
        return match ($role) {
            'student' => ClassEnrolment::where('student_user_id', $user->id)->whereNull('ended_on')->value('school_id')
                ?? StudentSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')->value('school_id'),
            'parent' => ParentSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')->orderByRaw('student_user_id is null')->value('school_id'),
            'teacher' => TeacherSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')->value('school_id'),
            default => SchoolStaff::where('user_id', $user->id)->value('school_id'),
        };
    }

    private static function student(User $user, string $look): array
    {
        $school = self::schoolFor($user, 'student');
        $inClass = $school !== null && ClassEnrolment::where('student_user_id', $user->id)->where('school_id', $school)->whereNull('ended_on')->exists();
        $little = $look === Look::LITTLE;

        $home = self::item($look === Look::TEEN ? 'Today' : 'Home', 'dashboard.student', [], 'home', ['dashboard.student']);
        $week = $inClass ? self::item($little ? 'My day' : 'My week', 'school-erp.timetable', [$school], $little ? 'sun' : 'calendar') : null;
        $exams = $little ? null : self::item('Exams', 'competitive-exams.index', [], 'pencil', ['competitive-exams.*']);
        $record = $school !== null && ClassEnrolment::where('student_user_id', $user->id)->where('school_id', $school)->exists()
            ? self::item($look === Look::TEEN ? 'Results' : 'My school record', 'school-erp.student', [$school, $user->id], 'atip', ['school-erp.student', 'school-erp.report-card']) : null;
        $news = $school !== null ? self::item($little ? 'News' : 'Notices', 'school-erp.notices', [$school], 'chat') : null;
        $help = self::item('Help', 'help', [], 'hand');
        // An account the school can still get into does not open these (LimitSchoolMadeAccounts).
        $own = ! $user->isSchoolMade();
        $growth = $own ? self::item($little ? 'I am growing' : ($look === Look::TEEN ? 'My growth' : 'Growth'), 'growth.show', [$user->id], 'sprout', ['growth.*']) : null;
        $likes = $own ? self::item($look === Look::TEEN ? 'Career ideas' : 'Things I like', 'career.show', [$user->id], $look === Look::TEEN ? 'route' : 'heart') : null;
        $report = $own ? self::item('Report a problem', 'complaints.create', [], 'flag', ['complaints.*', 'retaliation.*', 'appeals.*']) : null;
        $find = self::item('Find a school', 'schools.index', [], 'search', ['schools.*', 'improvement.show']);
        $history = self::item('My history', 'school-erp.history', [$user->id], 'clock');
        $rate = $own && $school !== null ? self::item('Rate my teachers', 'feedback.index', [], 'heart', ['feedback.*', 'teacher-feedback.*']) : null;

        [$main, $rest] = match ($look) {
            Look::LITTLE => [[$home, $help], [$week, $news, $growth, $likes, $record, $history, $rate]],
            Look::EXPLORER => [[$home, $week, $exams, $help], [$growth, $likes, $record, $history, $news, $rate, $report]],
            default => [[$home, $exams, $record, $growth], [$week, $news, $history, $likes, $rate, $help, $report]],
        };

        return [self::keep($main), ['School' => self::keep([...$rest, $find])]];
    }

    private static function parent(User $user): array
    {
        $school = self::schoolFor($user, 'parent');
        $children = app(DevelopmentAccessService::class)->guardianChildIds($user);
        $records = ClassEnrolment::whereIn('student_user_id', $children)->get(['student_user_id', 'school_id'])->unique('student_user_id');
        $only = count($children) === 1 ? $records->first() : null;

        return [self::keep([
            self::item('Home', 'dashboard.parent', [], 'home', ['dashboard.parent']),
            $only ? self::item('My child', 'school-erp.student', [$only->school_id, $only->student_user_id], 'users', ['school-erp.student', 'school-erp.report-card']) : null,
            $school ? self::item('Notices', 'school-erp.notices', [$school], 'chat') : self::item('Consent', 'consent.manage', [], 'shield', ['consent.*']),
            self::item('Schools', 'schools.index', [], 'school', ['schools.*', 'improvement.show']),
        ]), ['Your say' => self::keep([
            $only ? self::item('My child’s history', 'school-erp.history', [$only->student_user_id], 'clock') : null,
            $school ? self::item('Consent', 'consent.manage', [], 'shield', ['consent.*']) : null,
            self::item('Rate teachers and school', 'feedback.index', [], 'heart', ['feedback.*', 'teacher-feedback.*']),
            self::item('Report a problem', 'complaints.create', [], 'flag', ['complaints.*', 'retaliation.*', 'appeals.*']),
            self::item('Online exam results', 'competitive-exams.index', [], 'pencil', ['competitive-exams.*']),
            self::item('My data requests', 'privacy.requests', [], 'lock'),
            self::item('How India compares', 'benchmarks.index', [], 'globe'),
        ])]];
    }

    private static function teacher(User $user): array
    {
        $school = self::schoolFor($user, 'teacher');
        $at = fn (string $label, string $route, string $icon, array $active = []): ?array => $school ? self::item($label, $route, [$school], $icon, $active) : null;

        return [self::keep([
            self::item('Today', 'dashboard.teacher', [], 'home', ['dashboard.teacher']),
            $at('Attendance', 'school-erp.attendance', 'check'),
            $at('Marks', 'school-erp.exams', 'pencil', ['school-erp.exams', 'school-erp.exam', 'school-erp.paper']),
            $at('Notices', 'school-erp.notices', 'chat'),
        ]), ['Teaching' => self::keep([
            $at('Timetable', 'school-erp.timetable', 'calendar'),
            $at('Student leave', 'school-erp.leave', 'pending'),
            $at('Syllabus', 'school-erp.topics', 'route'),
            self::item('Question bank', 'competitive-exams.bank', [], 'pencil'),
            self::item('Exam reports', 'competitive-exams.index', [], 'book', ['competitive-exams.index', 'competitive-exams.class', 'competitive-exams.analysis', 'competitive-exams.results', 'competitive-exams.result']),
            self::item('What students and parents say', 'feedback.mine', [], 'heart'),
            self::item('Find a school', 'schools.index', [], 'search', ['schools.*', 'improvement.show']),
        ])]];
    }

    private static function office(User $user): array
    {
        $school = self::schoolFor($user, 'school_admin');
        $home = self::item('Today', 'dashboard.school', [], 'home', ['dashboard.school']);

        if ($school === null) {
            return [[$home], ['School' => [self::item('Register a school', 'schools.register', [], 'plus'), self::item('Find a school', 'schools.index', [], 'search', ['schools.*'])]]];
        }

        $at = fn (string $label, string $route, string $icon, array $active = []): array => self::item($label, $route, [$school], $icon, $active);
        // These three are parts of the office's home.
        $part = fn (string $label, string $id, string $icon): array => ['key' => $id, 'label' => __($label), 'href' => route('dashboard.school').'#'.$id, 'active' => false, 'icon' => $icon, 'badge' => 0];

        return [[
            $home,
            $at('Attendance', 'school-erp.attendance', 'check'),
            $at('Exams', 'school-erp.exams', 'pencil', ['school-erp.exams', 'school-erp.exam', 'school-erp.paper', 'school-erp.report-card']),
            $at('Notices', 'school-erp.notices', 'chat'),
        ], [
            'People' => [
                $at('Classes and students', 'school-erp.classes', 'users', ['school-erp.classes', 'school-erp.class', 'school-erp.import', 'school-erp.new-year', 'school-erp.student']),
                $at('Student leave', 'school-erp.leave', 'pending'),
                $part('Approvals', 'approvals', 'check'),
                $part('Invite someone', 'invite', 'mail'),
                $part('Complaints', 'complaints', 'flag'),
                $at('What students and parents say', 'feedback.school', 'heart'),
            ],
            'Teaching' => [
                $at('Timetable', 'school-erp.timetable', 'calendar'),
                $at('Syllabus', 'school-erp.topics', 'route'),
                self::item('Competitive exams', 'competitive-exams.index', [], 'book', ['competitive-exams.index', 'competitive-exams.schedule', 'competitive-exams.class', 'competitive-exams.analysis', 'competitive-exams.results', 'competitive-exams.result']),
                self::item('Online exam results', 'competitive-exams.school', [], 'grid'),
                $at('Academic records', 'academic-records.index', 'atip'),
            ],
            'School page' => [
                $at('Fees', 'fees.manage', 'rupee'),
                $at('Facilities', 'facilities.manage', 'school'),
                $at('Courses', 'courses.manage', 'education'),
                $at('Exams & coaching', 'exams.manage', 'clock'),
                $at('Improvement', 'improvement.show', 'repeat'),
                $at('Public page', 'schools.show', 'external'),
            ],
        ]];
    }

    private static function item(string $label, string $route, array $parameters, string $icon, array $active = [], int $badge = 0): array
    {
        return [
            'key' => str_replace('.', '-', $route), 'label' => __($label), 'href' => route($route, $parameters),
            'active' => request()->routeIs(...($active ?: [$route])), 'icon' => $icon, 'badge' => $badge,
        ];
    }

    /** @return list<array> without the places this person does not have */
    private static function keep(array $items): array
    {
        return array_values(array_filter($items));
    }
}
