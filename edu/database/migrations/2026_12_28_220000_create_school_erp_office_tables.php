<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * School ERP release 2: accounts the school makes for its students, moving to
 * a new year, the timetable and notices (SCHOOL_ERP_PLAN.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // The school that made this sign-in and can still reset it. Null
            // once the student confirms an email of their own (User::booted).
            $table->foreignId('managed_by_school_id')->nullable()->constrained('schools')->nullOnDelete();
            $table->boolean('password_change_required')->default(false);
        });

        Schema::table('student_school_relationships', function (Blueprint $table) {
            $table->string('admission_no', 30)->nullable();
        });

        Schema::table('invitations', function (Blueprint $table) {
            // The child a parent is invited for.
            $table->foreignId('student_user_id')->nullable()->constrained('users')->cascadeOnDelete();
        });

        Schema::table('schools', function (Blueprint $table) {
            $table->unsignedSmallInteger('periods_per_day')->default(8);
        });

        DB::statement('create unique index student_school_one_admission_no on student_school_relationships (school_id, lower(admission_no)) where admission_no is not null');

        Schema::create('school_year_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            // Null means the student leaves.
            $table->foreignId('to_class_id')->nullable()->constrained('school_classes')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'student_user_id'], 'school_year_moves_student_unique');
        });

        Schema::create('timetable_lessons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            // Subject and teacher both come from here, so the timetable can
            // never name a teacher who does not teach the class.
            $table->foreignId('class_teaching_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('weekday');
            $table->unsignedSmallInteger('period');
            $table->string('room', 40)->nullable();
            $table->timestamps();

            $table->unique(['school_class_id', 'weekday', 'period'], 'timetable_lessons_class_unique');
        });

        Schema::create('school_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->text('body');
            $table->enum('audience', ['all', 'staff', 'families', 'class']);
            $table->foreignId('school_class_id')->nullable()->constrained()->cascadeOnDelete();
            $table->date('show_from');
            $table->foreignId('written_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'show_from'], 'school_notices_school_idx');
        });

        Schema::create('school_notice_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_notice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['school_notice_id', 'user_id'], 'school_notice_reads_once_unique');
        });
    }

    public function down(): void
    {
        foreach (['school_notice_reads', 'school_notices', 'timetable_lessons', 'school_year_moves'] as $table) {
            Schema::dropIfExists($table);
        }

        DB::statement('drop index if exists student_school_one_admission_no');

        Schema::table('schools', fn (Blueprint $table) => $table->dropColumn('periods_per_day'));
        Schema::table('invitations', fn (Blueprint $table) => $table->dropConstrainedForeignId('student_user_id'));
        Schema::table('student_school_relationships', fn (Blueprint $table) => $table->dropColumn('admission_no'));
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('managed_by_school_id');
            $table->dropColumn('password_change_required');
        });
    }
};
