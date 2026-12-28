<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the exam analysis and the emailed report cards need: a topic and a
 * description on each question, the class a student was in when they sat a
 * paper, and one row per report card per guardian.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_questions', function (Blueprint $table) {
            // Null falls back to the subject in every analysis.
            $table->string('topic', 80)->nullable();
            // Shown to the student with the question: how it is to be answered.
            $table->text('description')->nullable();
        });

        Schema::table('exam_attempts', function (Blueprint $table) {
            // Kept from the day of the exam: next year the student is in another class.
            $table->string('class_grade', 20)->nullable();
        });

        Schema::create('exam_report_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_attempt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guardian_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('tries')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['exam_attempt_id', 'guardian_user_id'], 'exam_report_emails_once_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_report_emails');

        Schema::table('exam_attempts', fn (Blueprint $table) => $table->dropColumn('class_grade'));
        Schema::table('exam_questions', fn (Blueprint $table) => $table->dropColumn(['topic', 'description']));
    }
};
