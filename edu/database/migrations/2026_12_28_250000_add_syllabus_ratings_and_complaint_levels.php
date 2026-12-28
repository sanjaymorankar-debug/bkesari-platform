<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Owner's decisions of 28 Dec 2026.
 *
 * Syllabus: the chapters of a subject have an order and a number of teaching
 * days, so every class has a plan. Ratings: how the student feels, and boxes to
 * tick, beside the scores. Complaints: four levels of authority, two of the
 * state and two of the centre, each with a last date, and a record of what each
 * one did that the vigilance team reviews.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_topics', function (Blueprint $table) {
            $table->unsignedSmallInteger('position')->default(0);
            $table->unsignedSmallInteger('days')->default(1);
        });

        $last = [];
        foreach (DB::table('exam_topics')->orderBy('id')->get(['id', 'standard', 'subject']) as $topic) {
            $key = $topic->standard.'|'.$topic->subject;
            DB::table('exam_topics')->where('id', $topic->id)->update(['position' => $last[$key] = ($last[$key] ?? 0) + 1]);
        }

        Schema::table('class_topics', function (Blueprint $table) {
            // The teacher will teach it again, and why.
            $table->boolean('revisit')->default(false);
            $table->string('revisit_note', 300)->nullable();
        });

        foreach (['teacher_feedback', 'school_feedback'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('feeling', 10)->nullable();
                $table->json('ticked')->nullable();
            });
        }

        Schema::table('complaints', function (Blueprint $table) {
            $table->unsignedSmallInteger('level')->default(1);
            $table->timestamp('level_due_at')->nullable();
            // A new complaint goes to the authorities, and to the school only if the
            // submitter ticks it or an officer asks the school. Older ones were the school's.
            $table->boolean('school_can_see')->default(true);
            $table->index(['level', 'level_due_at'], 'complaints_level_due_idx');
        });

        Schema::create('complaint_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('complaint_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('level');
            $table->unsignedSmallInteger('officers')->default(0);
            $table->timestamp('reached_at')->nullable();
            $table->timestamp('due_at')->nullable();
            // The officer's last action here. Never the submitter (ComplaintPolicy).
            $table->text('action')->nullable();
            $table->foreignId('acted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acted_at')->nullable();
            // Why it moved on: nobody, time, submitter, vigilance.
            $table->string('left_because', 12)->nullable();
            $table->timestamp('left_at')->nullable();
            // The vigilance team's reading of what was done.
            $table->string('review', 12)->nullable();
            $table->string('review_note', 1000)->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['complaint_id', 'id'], 'complaint_steps_complaint_idx');
        });

        // Officers of the centre and the vigilance team answer too.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('alter table complaint_responses drop constraint if exists complaint_responses_responder_type_check');
        } else {
            Schema::table('complaint_responses', fn (Blueprint $table) => $table->string('responder_type')->change());
        }

        $now = now()->toDateTimeString();
        // A new database gets its roles from RolesAndPermissionsSeeder.
        if (DB::table('roles')->exists() && ! DB::table('roles')->where('name', 'central_vigilance')->exists()) {
            DB::table('roles')->insert(['name' => 'central_vigilance', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('complaint_steps');
        Schema::table('complaints', function (Blueprint $table) {
            $table->dropIndex('complaints_level_due_idx');
            $table->dropColumn(['level', 'level_due_at', 'school_can_see']);
        });
        foreach (['teacher_feedback', 'school_feedback'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['feeling', 'ticked']));
        }
        Schema::table('class_topics', fn (Blueprint $table) => $table->dropColumn(['revisit', 'revisit_note']));
        Schema::table('exam_topics', fn (Blueprint $table) => $table->dropColumn(['position', 'days']));
    }
};
