<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'kind', 'exam_topic_id', 'school_id', 'title', 'standard', 'duration_minutes', 'instructions',
    'status', 'published_at', 'created_by_user_id', 'question_order', 'bank_questions',
])]
class CompetitiveExam extends Model
{
    /** Every full paper has exactly this many questions; publishing insists on it. */
    public const QUESTIONS_PER_EXAM = 200;

    /** A short paper on one topic has from 5 to 20. */
    public const TOPIC_QUESTIONS = [5, 20];

    public const FIRST_STANDARD = 4;

    public const LAST_STANDARD = 12;

    protected $attributes = ['status' => 'draft', 'duration_minutes' => 180, 'kind' => 'full', 'question_order' => 'adaptive'];

    /** How the questions reach the students. */
    public const ORDERS = [
        'adaptive' => 'Adjusts to each student: harder after right answers, easier after wrong ones',
        'shuffled' => 'The same questions for everyone, in a different order',
        'fixed' => 'The same questions for everyone, in the same order',
    ];

    protected function casts(): array
    {
        return [
            'standard' => 'integer',
            'duration_minutes' => 'integer',
            'bank_questions' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(ExamQuestion::class)->orderBy('position')->orderBy('id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(ExamTopic::class, 'exam_topic_id');
    }

    /** A short paper on one topic, given to a class when its teacher completes the topic. */
    public function isShort(): bool
    {
        return $this->kind === 'topic';
    }

    /** The most questions this paper can hold. */
    public function room(): int
    {
        return $this->isShort() ? self::TOPIC_QUESTIONS[1] : self::QUESTIONS_PER_EXAM;
    }

    /** A short paper with no questions of its own: every question comes from the bank. */
    public function isFromBank(): bool
    {
        return $this->bank_questions !== null;
    }

    /** How many questions a student answers. */
    public function length(): int
    {
        return $this->bank_questions ?? (int) ($this->questions_count ?? $this->questions()->count());
    }

    public function hasEnoughQuestions(int $count): bool
    {
        if ($this->isFromBank()) {
            return true;
        }

        return $this->isShort() ? $count >= self::TOPIC_QUESTIONS[0] && $count <= self::TOPIC_QUESTIONS[1] : $count === self::QUESTIONS_PER_EXAM;
    }

    /** The classes this paper is set for, at any school. */
    public function classSettings(): HasMany
    {
        return $this->hasMany(ExamClassSetting::class);
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    /** @return list<int> */
    public static function standards(): array
    {
        return range(self::FIRST_STANDARD, self::LAST_STANDARD);
    }
}
