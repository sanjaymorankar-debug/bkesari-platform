<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Before results go to families, the class teacher compares names and marks.
 * A mark typed in the next student's row adds up perfectly well, so only
 * somebody who knows the class can see it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_exams', function (Blueprint $table) {
            $table->foreignId('checked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('school_exams', function (Blueprint $table) {
            $table->dropConstrainedForeignId('checked_by_user_id');
            $table->dropColumn('checked_at');
        });
    }
};
