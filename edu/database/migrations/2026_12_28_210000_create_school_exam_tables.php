<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exams a school holds itself: teachers enter marks, someone else publishes
 * them, families get a report card (SCHOOL_ERP_PLAN.md).
 *
 * Beside `competitive_exams`, which students sit online and the platform
 * marks, and `external_exams`, which lists outside exams a school offers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['school_class_id', 'name'], 'school_exams_name_unique');
        });

        Schema::create('school_exam_papers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_subject_id')->constrained()->cascadeOnDelete();
            // The marks rule as it stood when the paper was added, so a later
            // change to App\Support\MarksRules never re-marks an old paper.
            $table->json('rule');
            $table->date('day')->nullable();
            $table->enum('status', ['draft', 'sent'])->default('draft');
            $table->timestamps();

            $table->unique(['school_exam_id', 'school_subject_id'], 'school_exam_papers_subject_unique');
        });

        Schema::create('school_exam_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_exam_paper_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            $table->json('scores');
            $table->foreignId('entered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_exam_paper_id', 'student_user_id'], 'school_exam_marks_student_unique');
        });

        Schema::create('school_exam_remarks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('remark', 400);
            $table->timestamps();

            $table->unique(['school_exam_id', 'student_user_id'], 'school_exam_remarks_student_unique');
        });

        // What families see. A correction adds a version; nothing is changed.
        Schema::create('school_report_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            $table->json('body');
            $table->timestamps();

            $table->unique(['school_exam_id', 'student_user_id', 'version'], 'school_report_cards_version_unique');
            $table->index('student_user_id', 'school_report_cards_student_idx');
        });

        Schema::create('school_mark_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_exam_paper_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            $table->json('scores');
            $table->string('reason', 300);
            $table->enum('status', ['waiting', 'approved', 'refused'])->default('waiting');
            $table->foreignId('asked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        DB::statement("create unique index school_mark_corrections_one_waiting on school_mark_corrections (school_exam_paper_id, student_user_id) where status = 'waiting'");
    }

    public function down(): void
    {
        foreach (['school_mark_corrections', 'school_report_cards', 'school_exam_remarks', 'school_exam_marks', 'school_exam_papers', 'school_exams'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
