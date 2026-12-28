<?php

namespace App\Livewire\Concerns;

use App\Support\PersonalDetails;
use App\Support\RatingForm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The part a teacher's and a school's rating share. Nothing is filled in
 * beforehand: a question left alone is no answer, not a middle one.
 */
trait CollectsRating
{
    /** @var array<string, int|string|null> component key => 1 to 5 */
    public array $scores = [];

    public string $feeling = '';

    /** @var list<string> */
    public array $ticked = [];

    public string $overallComment = '';

    /**
     * @param  list<string>  $components  keys that may be scored
     * @param  list<string>  $boxes
     * @return array{dimension_scores: array<string, int>, feeling: ?string, ticked: list<string>, overall_comment: ?string, submitted_at: Carbon}
     *
     * @throws ValidationException
     */
    protected function ratingAnswers(array $components, array $boxes): array
    {
        $this->validate([
            'scores.*' => ['nullable', 'integer', 'between:1,5'],
            'feeling' => ['nullable', Rule::in(array_keys(RatingForm::FEELINGS))],
            'ticked' => ['array'],
            'ticked.*' => [Rule::in($boxes)],
            'overallComment' => ['nullable', 'string', 'max:2000'],
        ]);

        $scores = array_map('intval', array_filter(array_intersect_key($this->scores, array_flip($components)), fn ($v): bool => $v !== null && $v !== ''));
        $comment = trim($this->overallComment);

        if ($scores === [] && $this->feeling === '' && $this->ticked === [] && $comment === '') {
            throw ValidationException::withMessages(['scores' => 'Answer at least one question, or write something.']);
        }

        return [
            'dimension_scores' => $scores, 'feeling' => $this->feeling ?: null, 'ticked' => array_values(array_unique($this->ticked)),
            // People sign what they write; the reader must not learn who it was.
            'overall_comment' => $comment === '' ? null : PersonalDetails::removeFrom($comment, Auth::user()), 'submitted_at' => now(),
        ];
    }

    /** One rating a month from one person, so nobody counts twice. A later one replaces it. */
    protected function monthStart(): Carbon
    {
        return now('Asia/Kolkata')->startOfMonth()->utc();
    }

    protected function thank(string $about): void
    {
        Session::flash('rated', $about);
        Session::forget('rated_serious');

        if (RatingForm::isSerious($this->feeling, $this->ticked)) {
            Session::flash('rated_serious', true);
        }
    }
}
