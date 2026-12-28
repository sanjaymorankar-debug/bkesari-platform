<?php

namespace Database\Seeders;

use App\Models\CompetitiveExam;
use App\Services\ExamPaperService;
use App\Support\StarterExam\StarterPaper;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One 200-question platform paper for each standard from 4 to 12.
 *
 * Safe to run again: a standard that already has its starter paper is skipped,
 * so nothing a setter or student has done is touched. Papers arrive as drafts:
 * a teacher should read one before children are marked on it. Only the demo
 * data (DatabaseSeeder) publishes them straight away. To run it on its own:
 *     php artisan db:seed --class=CompetitiveExamSeeder
 */
class CompetitiveExamSeeder extends Seeder
{
    public function run(bool $publish = false): void
    {
        foreach (CompetitiveExam::standards() as $standard) {
            $title = "Std {$standard} starter paper";

            if (CompetitiveExam::whereNull('school_id')->where('title', $title)->exists()) {
                continue;
            }

            DB::transaction(function () use ($standard, $title, $publish): void {
                $exam = CompetitiveExam::create([
                    'title' => $title,
                    'standard' => $standard,
                    'duration_minutes' => 180,
                    'instructions' => 'Mathematics, reasoning, science, English and general knowledge.',
                    'status' => $publish ? 'published' : 'draft',
                    'published_at' => $publish ? now() : null,
                ]);

                app(ExamPaperService::class)->insertQuestions($exam, StarterPaper::questions($standard));
            });
        }
    }
}
