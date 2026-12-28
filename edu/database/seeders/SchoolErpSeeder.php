<?php

namespace Database\Seeders;

use App\Models\ClassTeaching;
use App\Models\School;
use App\Models\SchoolSubject;
use App\Models\User;
use App\Services\SchoolClassService;
use App\Services\SchoolErpAccess;
use App\Services\SchoolNoticeService;
use App\Services\TimetableService;
use Illuminate\Database\Seeder;

/** One class at the demo school, so the ERP screens open with something in them. */
class SchoolErpSeeder extends Seeder
{
    public function run(SchoolClassService $classes): void
    {
        $school = School::first();
        $admin = User::where('email', 'school.admin@test.agtci.com')->first();
        $teacher = User::where('email', 'teacher@test.agtci.com')->first();
        $student = User::where('email', 'student@test.agtci.com')->first();

        if (! $school || ! $admin || ! $teacher || ! $student || $school->years()->exists()) {
            return;
        }

        $start = now()->month >= 4 ? now()->year : now()->year - 1;
        $year = $classes->addYear($admin, $school, $start.'-'.substr((string) ($start + 1), 2), "{$start}-04-01", ($start + 1).'-03-31');
        $class = $classes->addClass($admin, $year, '8', 'A', 40);
        $classes->setClassTeacher($admin, $class, $teacher->id);

        foreach (['Mathematics', 'English', 'Science'] as $name) {
            $subject = SchoolSubject::create(['school_id' => $school->id, 'name' => $name]);
            ClassTeaching::create(['school_class_id' => $class->id, 'school_subject_id' => $subject->id, 'teacher_user_id' => $teacher->id]);
        }

        $classes->enrol($admin, $class, $student->id);

        foreach ($class->teachings()->orderBy('id')->get() as $i => $teaching) {
            app(TimetableService::class)->add($admin, $class, $teaching->id, 1, $i + 1, null);
        }

        app(SchoolNoticeService::class)->write($admin, $school->id, 'Welcome to the new school pages',
            'Attendance, leave, the timetable and report cards are here from now on.', 'all', null, SchoolErpAccess::today());
    }
}
