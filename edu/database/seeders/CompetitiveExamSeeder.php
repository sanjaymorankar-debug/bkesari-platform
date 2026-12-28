<?php

namespace Database\Seeders;

use App\Models\CompetitiveExam;
use App\Models\ExamTopic;
use App\Services\ExamPaperService;
use App\Support\StarterExam\StarterPaper;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One 200-question platform paper for each standard from 4 to 12, and their
 * topics as the first syllabus. The demo data also gets a short paper on each.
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

                foreach ($exam->questions()->whereNotNull('topic')->reorder()->distinct()->orderBy('subject')->orderBy('topic')->get(['subject', 'topic']) as $q) {
                    $topic = ExamTopic::firstOrCreate(['standard' => $standard, 'subject' => $q->subject, 'name' => $q->topic]);

                    if ($publish) {
                        $this->shortPaper($topic);
                    }
                }
            });
        }
    }

    /** Ten questions on one topic, when the starter paper has enough. */
    private function shortPaper(ExamTopic $topic): void
    {
        $papers = app(ExamPaperService::class);
        $short = CompetitiveExam::create([
            'kind' => 'topic', 'exam_topic_id' => $topic->id, 'title' => $topic->name.': short paper', 'standard' => $topic->standard, 'duration_minutes' => 15,
        ]);

        $papers->fillFromPapers($short, 10) >= CompetitiveExam::TOPIC_QUESTIONS[0] ? $papers->publish($short) : $papers->deleteDraft($short);
    }
}
