<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Competitive exams a student sits on the platform (Std 4 to 12, objective).
 *
 * Not to be confused with `external_exams`, which only records what outside
 * exams a school offers and what they cost.
 *
 * Marks live on the OPTION, not on the question: the question setter decides
 * what each tick is worth, so a question's full marks are simply the sum of
 * its correct options and two questions need not carry the same marks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competitive_exams', function (Blueprint $table) {
            $table->id();
            // Null means a platform paper, open to every school.
            $table->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('title', 150);
            $table->unsignedSmallInteger('standard');
            $table->unsignedSmallInteger('duration_minutes')->default(180);
            $table->text('instructions')->nullable();
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['standard', 'status'], 'competitive_exams_standard_status_idx');
        });

        Schema::create('exam_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competitive_exam_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('subject', 60);
            $table->enum('answer_type', ['one_correct', 'multiple_correct']);
            $table->text('question_text');
            $table->text('explanation')->nullable();
            $table->timestamps();

            $table->index(['competitive_exam_id', 'position'], 'exam_questions_exam_position_idx');
        });

        Schema::create('exam_question_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_question_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->text('option_text');
            $table->boolean('is_correct')->default(false);
            // What ticking this option adds. Zero or negative on a wrong one.
            $table->decimal('marks', 6, 2)->default(0);
            $table->timestamps();

            $table->unique(['exam_question_id', 'position'], 'exam_question_options_position_unique');
        });

        Schema::create('exam_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competitive_exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ends_at');
            $table->timestamp('submitted_at')->nullable();
            // Filled in when the paper is marked.
            $table->decimal('marks_awarded', 8, 2)->nullable();
            $table->decimal('marks_available', 8, 2)->nullable();
            $table->unsignedSmallInteger('correct_count')->default(0);
            $table->unsignedSmallInteger('partly_correct_count')->default(0);
            $table->unsignedSmallInteger('incorrect_count')->default(0);
            $table->unsignedSmallInteger('unanswered_count')->default(0);
            $table->timestamps();

            // One sitting per student per paper.
            $table->unique(['competitive_exam_id', 'student_user_id'], 'exam_attempts_one_sitting_unique');
            $table->index('student_user_id', 'exam_attempts_student_idx');
        });

        Schema::create('exam_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_attempt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_question_id')->constrained()->cascadeOnDelete();
            $table->json('selected_option_ids');
            $table->boolean('marked_for_review')->default(false);
            $table->enum('result', ['correct', 'partly_correct', 'incorrect', 'unanswered'])->nullable();
            $table->decimal('marks_awarded', 6, 2)->nullable();
            $table->timestamps();

            $table->unique(['exam_attempt_id', 'exam_question_id'], 'exam_answers_once_per_question_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_answers');
        Schema::dropIfExists('exam_attempts');
        Schema::dropIfExists('exam_question_options');
        Schema::dropIfExists('exam_questions');
        Schema::dropIfExists('competitive_exams');
    }
};
