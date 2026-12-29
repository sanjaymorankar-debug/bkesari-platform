<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Ratings: ticked statements beside the scores, and whether the school may
 * read them. Ratings from before this were given on the promise that the
 * school never would, so they stay false.
 *
 * Complaints: which of four authorities has it, by when it must act, and every
 * step it went through (App\Services\ComplaintRouteService). No column here
 * names the person who complained.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['teacher_feedback', 'school_feedback'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('ticked')->nullable();
                $table->boolean('school_may_read')->default(false);
            });
        }

        Schema::table('complaints', function (Blueprint $table) {
            $table->unsignedSmallInteger('level')->default(1);
            // Null once the authority has acted, until the person answers.
            $table->timestamp('level_due_at')->nullable();
            $table->boolean('hidden_from_school')->default(false);
            $table->index(['level', 'level_due_at'], 'complaints_level_due_idx');
        });

        Schema::create('complaint_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('complaint_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('level');
            // sent, investigating, action, answered, escalated, overdue, review
            $table->string('kind', 20);
            // The officer, for the record of who acted. Never the person who complained.
            $table->foreignId('officer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['complaint_id', 'id'], 'complaint_steps_complaint_idx');
        });

        Schema::create('complaint_mails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('complaint_id')->constrained()->cascadeOnDelete();
            $table->foreignId('officer_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('subject', 200);
            $table->text('body');
            $table->unsignedSmallInteger('tries')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['sent_at', 'tries'], 'complaint_mails_due_idx');
        });

        // A new database gets its roles from RolesAndPermissionsSeeder.
        if (DB::table('roles')->exists() && ! DB::table('roles')->where('name', 'vigilance_officer')->exists()) {
            $now = now()->toDateTimeString();
            DB::table('roles')->insert(['name' => 'vigilance_officer', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('complaint_mails');
        Schema::dropIfExists('complaint_steps');
        Schema::table('complaints', function (Blueprint $table) {
            $table->dropIndex('complaints_level_due_idx');
            $table->dropColumn(['level', 'level_due_at', 'hidden_from_school']);
        });

        foreach (['teacher_feedback', 'school_feedback'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['ticked', 'school_may_read']));
        }
    }
};
