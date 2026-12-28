<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The question bank and the difficulty engine.
 *
 * A bank question is a question with no paper: it belongs to a chapter, has a
 * difficulty level and its own marks, and is used once the paper-setting team
 * has approved it. Students may now get different questions in one paper, so
 * every sitting keeps the questions it was given, in the student's own order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_questions', function (Blueprint $table) {
            // Null: a question of the bank, not of one paper.
            $table->unsignedBigInteger('competitive_exam_id')->nullable()->change();
        });

        Schema::table('exam_questions', function (Blueprint $table) {
            $table->foreignId('exam_topic_id')->nullable()->constrained()->cascadeOnDelete();
            // One small part of the chapter, so a question like it can follow a wrong answer.
            $table->string('point', 80)->nullable();
            // 1 easy, 2 medium, 3 hard.
            $table->unsignedSmallInteger('difficulty')->default(2);
            // No option is right: the answer is "None of these". Its marks are here, as no option can hold them.
            $table->boolean('none_correct')->default(false);
            $table->decimal('marks', 6, 2)->nullable();
            // waiting, approved, returned or retired. Null for a question written into a paper.
            $table->string('bank_status', 10)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 300)->nullable();

            $table->index(['exam_topic_id', 'bank_status', 'difficulty'], 'exam_questions_bank_idx');
        });

        Schema::table('competitive_exams', function (Blueprint $table) {
            // adaptive: each student's answers choose the next question. shuffled: the
            // same questions in another order. fixed: the same questions in one order.
            $table->string('question_order', 10)->default('adaptive');
            // How many questions a paper made only from the bank asks.
            $table->unsignedSmallInteger('bank_questions')->nullable();
        });

        Schema::table('exam_attempts', function (Blueprint $table) {
            $table->boolean('adaptive')->default(false);
            $table->boolean('offers_none')->default(false);
            $table->unsignedSmallInteger('question_total')->default(0);
            $table->unsignedSmallInteger('level_reached')->nullable();
        });

        Schema::create('exam_attempt_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_attempt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_question_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            // The order this student saw the options in. Null: as written.
            $table->json('option_order')->nullable();
            // Why the engine chose it: paper, level, again (like one just missed) or unreached.
            $table->string('reason', 10)->default('paper');
            // Set when the student leaves an adaptive question, and then the answer stays.
            $table->string('result', 20)->nullable();
            $table->timestamps();

            $table->unique(['exam_attempt_id', 'exam_question_id'], 'exam_attempt_questions_once_unique');
            $table->unique(['exam_attempt_id', 'position'], 'exam_attempt_questions_position_unique');
            $table->index('exam_question_id', 'exam_attempt_questions_question_idx');
        });

        // Papers begun before today had every question of the paper, in its order.
        $now = now()->toDateTimeString();
        DB::statement('insert into exam_attempt_questions (exam_attempt_id, exam_question_id, position, reason, created_at, updated_at) '
            ."select a.id, q.id, row_number() over (partition by a.id order by q.position, q.id), 'paper', ?, ? "
            .'from exam_attempts a join exam_questions q on q.competitive_exam_id = a.competitive_exam_id', [$now, $now]);
        DB::statement('update exam_attempts set question_total = (select count(*) from exam_attempt_questions s where s.exam_attempt_id = exam_attempts.id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_attempt_questions');
        Schema::table('exam_attempts', fn (Blueprint $table) => $table->dropColumn(['adaptive', 'offers_none', 'question_total', 'level_reached']));
        Schema::table('competitive_exams', fn (Blueprint $table) => $table->dropColumn(['question_order', 'bank_questions']));
        DB::table('exam_questions')->whereNull('competitive_exam_id')->delete();

        Schema::table('exam_questions', function (Blueprint $table) {
            $table->dropIndex('exam_questions_bank_idx');
            $table->dropConstrainedForeignId('exam_topic_id');
            $table->dropConstrainedForeignId('created_by_user_id');
            $table->dropConstrainedForeignId('reviewed_by_user_id');
            $table->dropColumn(['point', 'difficulty', 'none_correct', 'marks', 'bank_status', 'reviewed_at', 'review_note']);
        });

        Schema::table('exam_questions', fn (Blueprint $table) => $table->unsignedBigInteger('competitive_exam_id')->nullable(false)->change());
    }
};
