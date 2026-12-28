<?php

use App\Models\CompetitiveExam;
use App\Models\ExamQuestion;
use App\Models\ExamTopic;
use App\Services\ExamAccessService;
use App\Services\ExamPaperService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Where a question setter writes a paper and decides what each option is worth. */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    public CompetitiveExam $exam;

    public string $title = '';

    public string $duration = '';

    public string $instructions = '';

    public string $order = 'adaptive';

    public string $difficulty = '2';

    /** Null while adding a new question. */
    public ?int $questionId = null;

    public string $subject = 'Mathematics';

    public string $topic = '';

    public string $answerType = 'one_correct';

    public string $questionText = '';

    /** How this question is to be answered, shown to the student with it. */
    public string $description = '';

    public string $explanation = '';

    /** @var list<array{text: string, is_correct: bool, marks: string}> */
    public array $options = [];

    public string $flash = '';

    public function mount(CompetitiveExam $exam): void
    {
        $this->exam = $exam;
        $this->authorizeSetter();
        $this->fillDetails();
        $this->newQuestion();
    }

    private function authorizeSetter(): void
    {
        abort_unless(app(ExamAccessService::class)->canManage(Auth::user(), $this->exam), 403, 'Only the paper-setting team can write papers.');
    }

    private function fillDetails(): void
    {
        $this->title = $this->exam->title;
        $this->duration = (string) $this->exam->duration_minutes;
        $this->instructions = (string) $this->exam->instructions;
        $this->order = $this->exam->question_order;
    }

    public function saveDetails(): void
    {
        $this->authorizeSetter();
        abort_if($this->exam->refresh()->isPublished(), 422, 'Return the paper to draft first.');

        $data = $this->validate([
            'title' => ['required', 'string', 'max:150'],
            'duration' => ['required', 'integer', 'between:10,480'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'order' => ['required', 'in:'.implode(',', array_keys(CompetitiveExam::ORDERS))],
        ]);

        $this->exam->update([
            'title' => $data['title'],
            'duration_minutes' => (int) $data['duration'],
            'instructions' => $data['instructions'] ?: null,
            'question_order' => $data['order'],
        ]);
        $this->flash = 'Details saved.';
    }

    public function newQuestion(): void
    {
        $this->resetValidation();
        $this->questionId = null;
        $this->questionText = $this->description = $this->explanation = '';

        if ($this->exam->isShort()) {
            $this->subject = (string) $this->exam->topic?->subject;
            $this->topic = (string) $this->exam->topic?->name;
        }

        $this->options = array_fill(0, ExamQuestion::OPTIONS_PER_QUESTION, ['text' => '', 'is_correct' => false, 'marks' => '0']);
    }

    public function editQuestion(int $id): void
    {
        $this->authorizeSetter();
        $this->resetValidation();
        $question = $this->exam->questions()->with('options')->findOrFail($id);

        $this->questionId = $question->id;
        $this->subject = $question->subject;
        $this->topic = (string) $question->topic;
        $this->answerType = $question->answer_type;
        $this->difficulty = (string) $question->difficulty;
        $this->questionText = $question->question_text;
        $this->description = (string) $question->description;
        $this->explanation = (string) $question->explanation;
        $this->options = $question->options->map(fn ($o): array => [
            'text' => $o->option_text, 'is_correct' => $o->is_correct, 'marks' => (string) (float) $o->marks,
        ])->all();

        $this->dispatch('question-opened');
    }

    /** Ticking an option suggests its usual marks; the setter can overtype them. */
    public function updated(string $property): void
    {
        if (preg_match('/^options\.(\d)\.is_correct$/', $property, $match) && isset($this->options[(int) $match[1]])) {
            $i = (int) $match[1];
            $this->options[$i]['marks'] = $this->options[$i]['is_correct']
                ? ($this->answerType === 'one_correct' ? '4' : '1')
                : '0';
        }
    }

    public function saveQuestion(ExamPaperService $papers): void
    {
        $this->authorizeSetter();

        $data = $this->validate([
            'subject' => ['required', 'string', 'max:60'],
            'topic' => ['nullable', 'string', 'max:80'],
            'answerType' => ['required', 'in:'.implode(',', array_keys(ExamQuestion::ANSWER_TYPES))],
            'difficulty' => ['required', 'in:'.implode(',', array_keys(ExamQuestion::LEVELS))],
            'questionText' => ['required', 'string', 'max:2000'],
            'description' => ['nullable', 'string', 'max:1000'],
            'explanation' => ['nullable', 'string', 'max:2000'],
            'options' => ['required', 'array', 'size:'.ExamQuestion::OPTIONS_PER_QUESTION],
            'options.*.text' => ['required', 'string', 'max:500'],
            'options.*.is_correct' => ['boolean'],
            'options.*.marks' => ['bail', 'required', 'regex:/^-?\d{0,3}(\.\d{1,2})?$/', 'numeric', 'between:-100,100'],
        ], ['options.*.marks.regex' => 'Marks can have at most two decimal places.'], ['questionText' => 'question', 'options.*.text' => 'option', 'options.*.marks' => 'marks']);

        $isNew = $this->questionId === null;

        $papers->saveQuestion($this->exam, $this->questionId, [
            'subject' => trim($data['subject']),
            'topic' => trim((string) $data['topic']) ?: null,
            'answer_type' => $data['answerType'],
            'question_text' => $data['questionText'],
            'difficulty' => (int) $data['difficulty'],
            'description' => trim((string) $data['description']) ?: null,
            'explanation' => $data['explanation'] ?: null,
        ], array_map(fn (array $o): array => [
            'text' => trim($o['text']), 'is_correct' => (bool) $o['is_correct'], 'marks' => $o['marks'],
        ], array_values($data['options'])));

        $this->newQuestion();
        $this->flash = $isNew ? 'Question added.' : 'Question saved.';
    }

    public function deleteQuestion(int $id, ExamPaperService $papers): void
    {
        $this->authorizeSetter();
        $papers->deleteQuestion($this->exam, $id);

        if ($this->questionId === $id) {
            $this->newQuestion();
        }
        $this->flash = 'Question removed.';
    }

    public function publish(ExamPaperService $papers): void
    {
        $this->authorizeSetter();
        $papers->publish($this->exam);
        $this->flash = $this->exam->isShort() ? 'Published. A class gets it when its teacher marks the topic completed.'
            : 'Published. Every student in Std '.$this->exam->standard.' can now practise with it, and schools can set it for a class.';
    }

    public function returnToDraft(ExamPaperService $papers): void
    {
        $this->authorizeSetter();
        $papers->returnToDraft($this->exam);
        $this->flash = 'Back in draft. Students cannot see it until you publish again.';
    }

    public function addFromPapers(ExamPaperService $papers): void
    {
        $this->authorizeSetter();
        $added = $papers->fillFromPapers($this->exam, 10);
        $this->flash = $added === 0 ? 'No more questions on this topic in the other papers. Write your own below.'
            : "Added {$added} questions from other papers. Read each one before you publish.";
    }

    public function deletePaper(ExamPaperService $papers): void
    {
        $this->authorizeSetter();
        $papers->deleteDraft($this->exam);
        $this->redirectRoute('competitive-exams.index', navigate: true);
    }

    public function with(): array
    {
        $all = $this->exam->questions()->with('options')->get();

        return [
            'count' => $all->count(),
            'fullMarks' => $all->sum(fn (ExamQuestion $q): float => $q->fullMarks()),
            // Worth telling the setter: with no minus marks, ticking everything pays in full.
            'tickAllPays' => $all->filter(function (ExamQuestion $q): bool {
                $wrong = $q->options->where('is_correct', false);

                return $q->answer_type === 'multiple_correct' && $wrong->isNotEmpty()
                    && $wrong->every(fn ($o): bool => (float) $o->marks >= 0);
            })->count(),
            'questions' => $this->exam->questions()->with('options')->paginate(20),
            'short' => $this->exam->isShort(),
            'ready' => $this->exam->hasEnoughQuestions($all->count()),
            'needed' => $this->exam->isShort() ? implode(' to ', CompetitiveExam::TOPIC_QUESTIONS) : CompetitiveExam::QUESTIONS_PER_EXAM,
            'topics' => $all->pluck('topic')->filter()->unique()->sort()->values(),
            'noTopic' => $all->whereNull('topic')->count(),
            // The subjects of the team's own topic list first, then the usual ones.
            'subjects' => ExamTopic::where('standard', $this->exam->standard)->orderBy('subject')->distinct()->pluck('subject')
                ->concat(['Mathematics', 'Reasoning', 'Science', 'English', 'General knowledge', 'Social science', 'Computer science'])
                ->unique(fn (string $s): string => mb_strtolower($s))->values(),
            'formMarks' => collect($this->options)->where('is_correct', true)->sum(fn (array $o): float => (float) $o['marks']),
        ];
    }
}; ?>

<div>
    <x-slot name="title">{{ $exam->title }}</x-slot>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $exam->title }}</h2>
    </x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <div class="flex flex-wrap gap-6 text-sm">
            <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-indigo-600 hover:underline">All papers</a>
            <a href="{{ route('competitive-exams.topics', ['standard' => $exam->standard]) }}" wire:navigate class="text-indigo-600 hover:underline">Syllabus and short papers</a>
        </div>

        @if ($flash)
            <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div>
        @endif
        @error('publish') <div role="alert" class="bg-red-50 border border-red-200 text-red-800 rounded-lg p-4 text-sm">{{ $message }}</div> @enderror

        <div class="bg-white rounded-lg shadow p-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <div class="text-2xl font-bold text-gray-900">{{ $exam->isFromBank() ? $exam->bank_questions : $count }}{{ $short ? ' questions' : " of {$needed} questions" }}</div>
                    <div class="text-sm text-gray-600">@if ($short) Short paper on {{ $exam->topic?->name ?? 'a removed topic' }}, needs {{ $needed }} questions &middot; @endif Std {{ $exam->standard }} &middot; {{ $fullMarks }} marks in all &middot; {{ $exam->isPublished() ? 'Published' : 'Draft' }}</div>
                </div>
                <div class="flex flex-wrap gap-3">
                    @if ($exam->isFromBank())
                        <a href="{{ route('competitive-exams.bank', ['standard' => $exam->standard, 'subject' => $exam->topic?->subject, 'chapter' => $exam->exam_topic_id]) }}" wire:navigate class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Its questions, in the bank</a>
                    @elseif ($exam->isPublished())
                        <button type="button" wire:click="returnToDraft" class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Return to draft</button>
                    @else
                        <button type="button" wire:click="deletePaper" wire:confirm="Delete this draft and all its questions? This cannot be undone." class="px-4 py-2 text-sm rounded border border-gray-300 text-red-600 hover:bg-gray-50">Delete draft</button>
                        <button type="button" wire:click="publish" @disabled(! $ready) class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">Publish</button>
                    @endif
                </div>
            </div>
            @if ($tickAllPays > 0)
                <p class="mt-4 text-sm text-amber-900 bg-amber-50 border border-amber-200 rounded p-3">
                    {{ $tickAllPays }} {{ Str::plural('question', $tickAllPays) }} with several correct answers have wrong options worth 0. A student who ticks every option gets full marks there. Give wrong options minus marks to prevent that.
                </p>
            @endif
            @if ($noTopic > 0 && ! $exam->isPublished())
                <p class="mt-4 text-sm text-gray-600">{{ $noTopic }} {{ Str::plural('question', $noTopic) }} {{ $noTopic === 1 ? 'has' : 'have' }} no topic. The analysis will count {{ $noTopic === 1 ? 'it' : 'them' }} under the subject instead.</p>
            @endif
        </div>

        @if ($short && ! $exam->isPublished())
            <div class="bg-white rounded-lg shadow p-6 flex flex-wrap items-center justify-between gap-4">
                <p class="text-sm text-gray-600">Start from questions on {{ $exam->topic?->name }} in the platform's other papers, or write your own.</p>
                <x-erp-button type="button" quiet wire:click="addFromPapers" wire:loading.attr="disabled">Add 10 questions</x-erp-button>
            </div>
        @endif

        @unless ($exam->isPublished())
            <form wire:submit="saveDetails" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Paper details</h3>
                <div class="grid sm:grid-cols-3 gap-4">
                    <div class="sm:col-span-2">
                        <label for="title" class="block text-sm font-medium text-gray-700 mb-1">Title</label>
                        <input type="text" wire:model="title" id="title" maxlength="150" class="w-full rounded border-gray-300 text-sm">
                        @error('title') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="duration" class="block text-sm font-medium text-gray-700 mb-1">Time (minutes)</label>
                        <input type="number" wire:model="duration" id="duration" min="10" max="480" class="w-full rounded border-gray-300 text-sm">
                        @error('duration') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div>
                    <label for="instructions" class="block text-sm font-medium text-gray-700 mb-1">Instructions for students</label>
                    <textarea wire:model="instructions" id="instructions" rows="2" class="w-full rounded border-gray-300 text-sm"></textarea>
                    @error('instructions') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="order" class="block text-sm font-medium text-gray-700 mb-1">Questions</label>
                    <select wire:model="order" id="order" class="w-full rounded border-gray-300 text-sm">@foreach (CompetitiveExam::ORDERS as $key => $label) <option value="{{ $key }}">{{ $label }}</option> @endforeach</select>
                    <p class="text-xs text-gray-600 mt-1">A paper that adjusts also draws on the approved questions of the <a href="{{ route('competitive-exams.bank', ['standard' => $exam->standard]) }}" wire:navigate class="text-indigo-600 hover:underline">question bank</a>.</p>
                    @error('order') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <button type="submit" class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Save details</button>
            </form>

            <form wire:submit="saveQuestion" id="question-form" x-data x-on:question-opened.window="$el.scrollIntoView()" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">{{ $questionId ? 'Edit question' : 'Add a question' }}</h3>
                <div class="grid sm:grid-cols-4 gap-4">
                    <div>
                        <label for="subject" class="block text-sm font-medium text-gray-700 mb-1">Subject</label>
                        <input type="text" wire:model="subject" id="subject" list="subjects" @disabled($short) maxlength="60" class="w-full rounded border-gray-300 text-sm">
                        <datalist id="subjects">@foreach ($subjects as $s) <option value="{{ $s }}"></option> @endforeach</datalist>
                        @error('subject') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="topic" class="block text-sm font-medium text-gray-700 mb-1">Topic</label>
                        <input type="text" wire:model="topic" id="topic" list="topics" @disabled($short) maxlength="80" aria-describedby="topic-hint" class="w-full rounded border-gray-300 text-sm">
                        <datalist id="topics">@foreach ($topics as $t) <option value="{{ $t }}"></option> @endforeach</datalist>
                        <p id="topic-hint" class="text-xs text-gray-600 mt-1">Used to show how students did on each topic.</p>
                        @error('topic') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="answerType" class="block text-sm font-medium text-gray-700 mb-1">Answer type</label>
                        <select wire:model.live="answerType" id="answerType" class="w-full rounded border-gray-300 text-sm">
                            @foreach (ExamQuestion::ANSWER_TYPES as $key => $label) <option value="{{ $key }}">{{ $label }}</option> @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="difficulty" class="block text-sm font-medium text-gray-700 mb-1">Level</label>
                        <select wire:model="difficulty" id="difficulty" class="w-full rounded border-gray-300 text-sm">@foreach (ExamQuestion::LEVELS as $key => $label) <option value="{{ $key }}">{{ $label }}</option> @endforeach</select>
                    </div>
                </div>
                <div>
                    <label for="questionText" class="block text-sm font-medium text-gray-700 mb-1">Question</label>
                    <textarea wire:model="questionText" id="questionText" rows="2" class="w-full rounded border-gray-300 text-sm"></textarea>
                    @error('questionText') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="description" class="block text-sm font-medium text-gray-700 mb-1">Description: how to answer this question (optional)</label>
                    <textarea wire:model="description" id="description" rows="2" maxlength="1000" aria-describedby="description-hint" class="w-full rounded border-gray-300 text-sm"></textarea>
                    <p id="description-hint" class="text-xs text-gray-600 mt-1">Students see this with the question, for example "Tick every correct answer. Each is worth 1 mark; a wrong tick loses 1." Do not give the answer away.</p>
                    @error('description') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>

                <fieldset>
                    <legend class="text-sm font-medium text-gray-700 mb-2">Options, and the marks for ticking each one</legend>
                    <div class="space-y-3">
                        @foreach ($options as $i => $option)
                            @php $letter = chr(65 + $i); @endphp
                            <div wire:key="option-{{ $i }}" class="flex flex-wrap items-center gap-3">
                                <span class="text-sm font-medium text-gray-700">{{ $letter }}</span>
                                <input type="text" wire:model="options.{{ $i }}.text" id="option-{{ $i }}" aria-label="Option {{ $letter }}" maxlength="500" class="flex-1 min-w-48 rounded border-gray-300 text-sm">
                                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="options.{{ $i }}.is_correct" class="rounded text-indigo-600"> Correct</label>
                                <label class="flex items-center gap-2 text-sm">Marks <input type="number" step="0.01" wire:model.blur="options.{{ $i }}.marks" class="w-20 rounded border-gray-300 text-sm"></label>
                            </div>
                            @error("options.{$i}.text") <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            @error("options.{$i}.marks") <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        @endforeach
                    </div>
                    @error('options') <p role="alert" class="text-sm text-red-600 mt-2">{{ $message }}</p> @enderror
                    <p class="text-sm text-gray-600 mt-3">This question is worth <strong>{{ $formMarks }}</strong> marks. Wrong options can carry 0 or minus marks; a question never pays less than 0.</p>
                </fieldset>

                <div>
                    <label for="explanation" class="block text-sm font-medium text-gray-700 mb-1">Explanation shown after the exam (optional)</label>
                    <textarea wire:model="explanation" id="explanation" rows="2" class="w-full rounded border-gray-300 text-sm"></textarea>
                    @error('explanation') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="flex gap-3">
                    <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">{{ $questionId ? 'Save question' : 'Add question' }}</button>
                    @if ($questionId)
                        <button type="button" wire:click="newQuestion" class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Cancel</button>
                    @endif
                </div>
            </form>
        @endunless

        <div class="bg-white rounded-lg shadow p-6">
            <h3 class="font-semibold text-gray-900 mb-4">Questions</h3>
            @forelse ($questions as $question)
                <div wire:key="question-{{ $question->id }}" class="py-4 border-b last:border-0">
                    <div class="flex items-start justify-between gap-4">
                        <div class="flex-1">
                            <p class="text-sm font-medium text-gray-900">{{ $question->position }}. {{ $question->question_text }}</p>
                            <p class="text-xs text-gray-500 mt-1">{{ $question->subject }}{{ $question->topic ? ', '.$question->topic : '' }} &middot; {{ ExamQuestion::ANSWER_TYPES[$question->answer_type] }} &middot; {{ ExamQuestion::LEVELS[$question->difficulty] }} &middot; {{ $question->fullMarks() }} marks</p>
                            @if ($question->description) <p class="text-sm text-gray-600 mt-1 whitespace-pre-line">{{ $question->description }}</p> @endif
                        </div>
                        @unless ($exam->isPublished())
                            <div class="flex gap-3 text-sm">
                                <button type="button" wire:click="editQuestion({{ $question->id }})" class="text-indigo-600 hover:underline">Edit</button>
                                <button type="button" wire:click="deleteQuestion({{ $question->id }})" wire:confirm="Remove question {{ $question->position }}?" class="text-red-600 hover:underline">Remove</button>
                            </div>
                        @endunless
                    </div>
                    <ul class="mt-2 grid sm:grid-cols-2 gap-x-6 gap-y-1 text-sm">
                        @foreach ($question->options as $option)
                            <li class="{{ $option->is_correct ? 'text-green-800 font-medium' : 'text-gray-600' }}">
                                {{ $option->letter() }}. {{ $option->option_text }}
                                <span class="text-xs">({{ $option->is_correct ? 'correct, ' : '' }}{{ (float) $option->marks }})</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @empty
                <p class="text-sm text-gray-500">{{ $exam->isFromBank() ? 'Each student gets questions from the bank.' : 'No questions yet.' }}</p>
            @endforelse
            <div class="mt-4">{{ $questions->links() }}</div>
        </div>
    </div>
</div>
