<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * The online exam module on the school's own records.
 *
 * Papers are written by a paper-setting team of its own (role paper_setter),
 * never by teachers. The team keeps a list of topics and writes short papers on
 * them. School management sets a full paper for a class between two times; a
 * teacher marking a topic completed gives that class a short paper on it. A
 * sitting remembers the class the student was in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_class_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competitive_exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->timestamp('opens_at')->nullable();
            $table->timestamp('closes_at')->nullable();
            $table->foreignId('set_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // When the exam module sent the class's report out.
            $table->timestamp('shared_at')->nullable();
            $table->timestamps();

            $table->unique(['competitive_exam_id', 'school_class_id'], 'exam_class_settings_once_unique');
            $table->index('school_class_id', 'exam_class_settings_class_idx');
        });

        Schema::create('exam_topics', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('standard');
            $table->string('subject', 60);
            $table->string('name', 80);
            $table->timestamps();

            $table->unique(['standard', 'subject', 'name'], 'exam_topics_name_unique');
        });

        Schema::table('competitive_exams', function (Blueprint $table) {
            // full: 200 questions. topic: a short paper on one topic.
            $table->string('kind', 10)->default('full');
            $table->foreignId('exam_topic_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::create('class_topics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_topic_id')->constrained()->cascadeOnDelete();
            $table->date('completed_on');
            $table->foreignId('completed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // The short paper this gave the class. Null while there is none to give.
            $table->foreignId('exam_class_setting_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_class_id', 'exam_topic_id'], 'class_topics_once_unique');
        });

        // The topics the papers already have are the first syllabus.
        $now = now()->toDateTimeString();
        DB::table('exam_questions')->join('competitive_exams', 'competitive_exams.id', '=', 'exam_questions.competitive_exam_id')
            ->whereNull('competitive_exams.school_id')->whereNotNull('exam_questions.topic')
            ->distinct()->orderBy('standard')->orderBy('subject')->orderBy('topic')->get(['standard', 'subject', 'topic'])
            ->chunk(200)->each(fn ($rows) => DB::table('exam_topics')->insertOrIgnore($rows->map(fn ($r): array => [
                'standard' => $r->standard, 'subject' => $r->subject, 'name' => $r->topic, 'created_at' => $now, 'updated_at' => $now,
            ])->values()->all()));

        // A new database gets its roles from RolesAndPermissionsSeeder.
        if (DB::table('roles')->exists() && ! DB::table('roles')->where('name', 'paper_setter')->exists()) {
            DB::table('roles')->insert(['name' => 'paper_setter', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        Schema::table('exam_attempts', function (Blueprint $table) {
            $table->foreignId('school_class_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('exam_attempts', fn (Blueprint $table) => $table->dropConstrainedForeignId('school_class_id'));
        Schema::dropIfExists('class_topics');
        Schema::table('competitive_exams', function (Blueprint $table) {
            $table->dropConstrainedForeignId('exam_topic_id');
            $table->dropColumn('kind');
        });
        Schema::dropIfExists('exam_topics');
        Schema::dropIfExists('exam_class_settings');
    }
};
