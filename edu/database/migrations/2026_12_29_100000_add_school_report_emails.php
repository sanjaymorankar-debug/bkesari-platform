<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per school report card version per guardian, so each is emailed once. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_report_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_report_card_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guardian_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('tries')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['school_report_card_id', 'guardian_user_id'], 'school_report_emails_once_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_report_emails');
    }
};
