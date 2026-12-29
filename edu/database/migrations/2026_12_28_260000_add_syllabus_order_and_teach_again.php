<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The syllabus in the order it is taught, with the lessons each chapter needs,
 * and a teacher's list of completed chapters to teach again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_topics', function (Blueprint $table) {
            $table->unsignedSmallInteger('position')->default(0);
            $table->unsignedSmallInteger('days')->default(1);
            // The team has said this is the teaching order. Until then it binds no teacher:
            // the first chapters came from the starter papers, in alphabetical order.
            $table->boolean('in_order')->default(false);
        });

        // Chapters made before this keep the order they were made in.
        $last = [];
        foreach (DB::table('exam_topics')->orderBy('id')->get(['id', 'standard', 'subject']) as $topic) {
            $key = $topic->standard.'|'.$topic->subject;
            DB::table('exam_topics')->where('id', $topic->id)->update(['position' => $last[$key] = ($last[$key] ?? 0) + 1]);
        }

        Schema::table('class_topics', function (Blueprint $table) {
            $table->boolean('revisit')->default(false);
            $table->string('revisit_note', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('class_topics', fn (Blueprint $table) => $table->dropColumn(['revisit', 'revisit_note']));
        Schema::table('exam_topics', fn (Blueprint $table) => $table->dropColumn(['position', 'days', 'in_order']));
    }
};
