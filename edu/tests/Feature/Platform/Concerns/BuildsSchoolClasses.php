<?php

namespace Tests\Feature\Platform\Concerns;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolSubject;
use App\Models\User;
use App\Services\SchoolClassService;

/** A school with one class that has a class teacher, a maths teacher and students. Needs SetsUpPlatformData. */
trait BuildsSchoolClasses
{
    private School $school;

    private User $admin;

    private User $classTeacher;

    private User $mathsTeacher;

    private User $student;

    private SchoolClass $class;

    private SchoolSubject $maths;

    private function buildClass(): void
    {
        // A Wednesday inside the 2026-27 school year.
        $this->travelTo('2026-12-16 10:00:00');
        $this->school = $this->makeSchool()->refresh();
        $this->admin = $this->makeSchoolAdmin($this->school);
        $this->classTeacher = $this->makeVerifiedTeacher($this->school);
        $this->mathsTeacher = $this->makeVerifiedTeacher($this->school);
        $service = app(SchoolClassService::class);
        $year = $service->addYear($this->admin, $this->school, '2026-27', '2026-04-01', '2027-03-31');
        $this->class = $service->addClass($this->admin, $year, '8', 'A', 40);
        $this->maths = SchoolSubject::create(['school_id' => $this->school->id, 'name' => 'Mathematics']);
        $service->setClassTeacher($this->admin, $this->class, $this->classTeacher->id);
        $service->setTeaching($this->admin, $this->class, $this->maths->id, $this->mathsTeacher->id);
        $this->student = $this->enrolNew();
        $this->class->refresh();
    }

    private function enrolNew(?SchoolClass $class = null): User
    {
        $student = $this->makeVerifiedStudent($this->school);
        app(SchoolClassService::class)->enrol($this->admin, $class ?? $this->class, $student->id);

        return $student;
    }
}
