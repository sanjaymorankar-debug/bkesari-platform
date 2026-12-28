<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * School ERP release 1: years, classes, who teaches and studies in them,
 * daily attendance and leave (SCHOOL_ERP_PLAN.md).
 *
 * There is no second list of students. A class holds platform accounts that
 * the school has already verified (`student_school_relationships`), so one
 * child has one record across the ERP, exams, growth and health modules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            // ISO weekdays, 1 Monday to 7 Sunday.
            $table->string('working_days', 13)->default('1,2,3,4,5,6');
            $table->unsignedSmallInteger('min_attendance')->default(75);
        });

        Schema::create('school_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 20);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('is_current')->default(false);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'school_years_name_unique');
        });

        Schema::create('school_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_year_id')->constrained()->cascadeOnDelete();
            $table->string('name', 20);
            $table->string('division', 10)->default('A');
            $table->unsignedSmallInteger('seats')->default(40);
            $table->foreignId('class_teacher_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_year_id', 'name', 'division'], 'school_classes_name_unique');
            $table->index('class_teacher_user_id', 'school_classes_teacher_idx');
        });

        Schema::create('school_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'school_subjects_name_unique');
        });

        Schema::create('class_teachings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['school_class_id', 'school_subject_id'], 'class_teachings_subject_unique');
            $table->index('teacher_user_id', 'class_teachings_teacher_idx');
        });

        Schema::create('class_enrolments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('roll_no');
            $table->date('started_on');
            // The first day the student is no longer in the class.
            $table->date('ended_on')->nullable();
            $table->timestamps();

            $table->index(['student_user_id', 'ended_on'], 'class_enrolments_student_idx');
        });

        Schema::create('school_holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('name', 100);
            $table->timestamps();

            $table->unique(['school_id', 'day'], 'school_holidays_day_unique');
        });

        Schema::create('attendance_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->foreignId('taken_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_class_id', 'day'], 'attendance_sheets_day_unique');
        });

        Schema::create('attendance_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_sheet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('mark', ['present', 'late', 'absent', 'leave']);
            $table->timestamps();

            $table->unique(['attendance_sheet_id', 'student_user_id'], 'attendance_marks_student_unique');
            $table->index('student_user_id', 'attendance_marks_student_idx');
        });

        Schema::create('student_leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            $table->date('from_day');
            $table->date('to_day');
            $table->string('reason', 500);
            $table->enum('status', ['waiting', 'approved', 'refused', 'cancelled'])->default('waiting');
            $table->foreignId('asked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status'], 'student_leave_requests_queue_idx');
            $table->index(['student_user_id', 'from_day'], 'student_leave_requests_student_idx');
        });

        // One current year for a school, one current class for a student at a
        // school, one current holder of a roll number. Both engines have
        // partial indexes; Laravel's schema builder does not.
        DB::statement('create unique index school_years_one_current on school_years (school_id) where is_current');
        DB::statement('create unique index class_enrolments_one_current on class_enrolments (school_id, student_user_id) where ended_on is null');
        DB::statement('create unique index class_enrolments_one_roll on class_enrolments (school_class_id, roll_no) where ended_on is null');
    }

    public function down(): void
    {
        foreach (['student_leave_requests', 'attendance_marks', 'attendance_sheets', 'school_holidays', 'class_enrolments', 'class_teachings', 'school_subjects', 'school_classes', 'school_years'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('schools', fn (Blueprint $table) => $table->dropColumn(['working_days', 'min_attendance']));
    }
};
