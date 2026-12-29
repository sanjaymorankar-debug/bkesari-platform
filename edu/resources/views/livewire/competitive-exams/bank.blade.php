<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\CompetitiveExam;
use App\Models\ExamQuestion;
use App\Models\ExamTopic;
use App\Services\ExamAccessService;
use App\Services\QuestionBankService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * The question bank: one template for a question, a file template for many, and
 * the list. Teachers see their own questions; the paper-setting team sees all
 * and approves them.
 */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors, WithFileUploads, WithPagination;

    #[Url]
    public string $standard = '';

    #[Url]
    public string $subject = '';

    /** Chapter shown in the list; empty for all. */
    #[Url]
    public string $chapter = '';

    #[Url]
    public string $status = '';

    /** Null while writing a new question. */
    public ?int $questionId = null;

    public string $topicId = '';

    public string $level = '2';

    public string $answer = 'one';

    public string $question = '';

    /** @var list<array{text: string, is_correct: bool}> */
    public array $options = [];

    /** The right option where only one is right. */
    public string $right = '';

    public string $marks = '1';

    public bool $wrongCancels = true;

    public string $point = '';

    public string $description = '';

    public string $explanation = '';

    public $upload = null;

    /** The checked file, ready to add. */
    public string $checked = '';

    public int $ready = 0;

    public array $problems = [];

    /** Question being sent back, and why. */
    public ?int $returning = null;

    public string $note = '';

    public string $flash = '';

    public function mount(): void
    {
        $this->allowed();
        $this->standard = (string) $this->std();
        $this->subject = $this->shown();
        $this->blank();
    }

    private function allowed(): void
    {
        abort_unless(app(QuestionBankService::class)->canWrite(Auth::user()), 403, 'The question bank is for teachers of a verified school and the paper-setting team.');
    }

    private function std(): int
    {
        return in_array((int) $this->standard, CompetitiveExam::standards(), true) ? (int) $this->standard
            : (int) (ExamTopic::min('standard') ?? CompetitiveExam::FIRST_STANDARD);
    }

    private function subjects()
    {
        return ExamTopic::where('standard', $this->std())->orderBy('subject')->distinct()->pluck('subject');
    }

    private function shown(): string
    {
        return $this->subjects()->contains($this->subject) ? $this->subject : (string) $this->subjects()->first();
    }

    private function chapters()
    {
        return ExamTopic::where('standard', $this->std())->where('subject', $this->shown())->orderBy('position')->orderBy('id')->get();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['standard', 'subject'], true)) {
            $this->subject = $this->shown();
            $this->chapter = $this->topicId = '';
            $this->reset(['checked', 'ready', 'problems']);
        }

        if (in_array($property, ['standard', 'subject', 'chapter', 'status'], true)) {
            $this->resetPage();
        }

        if ($property === 'chapter' && $this->questionId === null) {
            $this->topicId = $this->chapter;
        }

        if ($property === 'answer') {
            // One mark for each right option is the rule where several are right.
            $this->marks = $this->answer === 'several' ? 'each' : ($this->marks === 'each' ? '1' : $this->marks);
        }

        if ($property === 'upload') {
            $this->reset(['checked', 'ready', 'problems']);
        }
    }

    public function blank(): void
    {
        $this->resetValidation();
        $this->reset(['questionId', 'question', 'right', 'point', 'description', 'explanation']);
        $this->options = array_fill(0, 4, ['text' => '', 'is_correct' => false]);
        $this->topicId = $this->topicId ?: $this->chapter;
    }

    public function addOption(): void
    {
        if (count($this->options) < QuestionBankService::OPTIONS[1]) {
            $this->options[] = ['text' => '', 'is_correct' => false];
        }
    }

    public function removeOption(): void
    {
        if (count($this->options) > QuestionBankService::OPTIONS[0]) {
            array_pop($this->options);
            $this->right = (int) $this->right >= count($this->options) ? '' : $this->right;
        }
    }

    public function save(QuestionBankService $bank): void
    {
        $this->allowed();
        $isNew = $this->questionId === null;

        $saved = $bank->save(Auth::user(), $this->questionId, [
            'exam_topic_id' => $this->topicId, 'level' => $this->level, 'question' => $this->question,
            'options' => array_map(fn (array $o, int $i): array => [
                'text' => $o['text'],
                'is_correct' => match ($this->answer) {
                    'one' => $this->right !== '' && (int) $this->right === $i, 'several' => (bool) $o['is_correct'], default => false,
                },
            ], $this->options, array_keys($this->options)),
            'none_correct' => $this->answer === 'none', 'marks' => $this->marks, 'wrong_cancels' => $this->wrongCancels,
            'point' => $this->point, 'description' => $this->description, 'explanation' => $this->explanation,
        ]);

        // The chapter, level, marks and part stay for the next question.
        $part = $this->point;
        $this->blank();
        $this->point = $part;
        $this->flash = $saved->bank_status === 'approved' ? ($isNew ? 'Question added to the bank.' : 'Question saved.')
            : ($isNew ? 'Question saved. Students can get it once the paper-setting team has approved it.' : 'Question saved and sent to the team again.');
    }

    public function edit(int $id, QuestionBankService $bank): void
    {
        $question = $bank->visibleTo(Auth::user())->with('options')->findOrFail($id);
        $this->resetValidation();
        $correct = $question->options->where('is_correct', true);
        $this->questionId = $question->id;
        $this->topicId = (string) $question->exam_topic_id;
        $this->level = (string) $question->difficulty;
        $this->answer = $question->none_correct ? 'none' : ($correct->count() > 1 ? 'several' : 'one');
        $this->question = $question->question_text;
        $this->options = $question->options->map(fn ($o): array => ['text' => $o->option_text, 'is_correct' => $o->is_correct])->values()->all();
        $this->right = $this->answer === 'one' ? (string) $question->options->values()->search(fn ($o): bool => $o->is_correct) : '';
        $this->marks = $this->answer === 'several' && $correct->every(fn ($o): bool => (float) $o->marks === 1.0) ? 'each' : (string) (int) $question->marks;
        $this->wrongCancels = $this->answer !== 'several' || $question->options->where('is_correct', false)->contains(fn ($o): bool => (float) $o->marks < 0) || $question->options->every('is_correct');
        $this->point = (string) $question->point;
        $this->description = (string) $question->description;
        $this->explanation = (string) $question->explanation;
        $this->dispatch('bank-question-opened');
    }

    public function approve(int $id, QuestionBankService $bank): void
    {
        $bank->approve(Auth::user(), $bank->visibleTo(Auth::user())->findOrFail($id));
        $this->flash = 'Approved. Students can get it from now on.';
    }

    /** @param list<int> $ids the waiting questions on the screen */
    public function approveShown(array $ids, QuestionBankService $bank): void
    {
        $this->allowed();
        $chapter = $this->chapters()->firstWhere('id', (int) $this->chapter);
        abort_if($chapter === null, 422, 'Choose a chapter first.');
        $count = $bank->approveShown(Auth::user(), $chapter, array_map('intval', $ids));
        $this->reset(['returning', 'note']);
        $this->resetPage();
        $this->flash = $count.' '.Str::plural('question', $count).' approved. Students can get '.($count === 1 ? 'it' : 'them').' from now on.';
    }

    public function askReturn(int $id): void
    {
        $this->resetValidation('note');
        [$this->returning, $this->note] = [$id, ''];
    }

    public function sendBack(QuestionBankService $bank): void
    {
        $bank->sendBack(Auth::user(), $bank->visibleTo(Auth::user())->findOrFail((int) $this->returning), $this->note);
        $this->reset(['returning', 'note']);
        $this->flash = 'Sent back to the teacher.';
    }

    public function retire(int $id, QuestionBankService $bank): void
    {
        $bank->retire(Auth::user(), $bank->visibleTo(Auth::user())->findOrFail($id));
        $this->flash = 'Taken out. No student will get it from now on.';
    }

    public function delete(int $id, QuestionBankService $bank): void
    {
        $bank->delete(Auth::user(), $bank->visibleTo(Auth::user())->findOrFail($id));
        $this->questionId === $id && $this->blank();
        $this->flash = 'Question deleted.';
    }

    public function template(QuestionBankService $bank)
    {
        $this->allowed();
        $chapter = $this->chapters()->firstWhere('id', (int) $this->chapter) ?? $this->chapters()->first();

        return response()->streamDownload(fn () => print ($bank->template($chapter?->name)), 'question-template-std-'.$this->std().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function check(QuestionBankService $bank): void
    {
        $this->reset(['checked', 'ready', 'problems', 'flash']);
        $this->validate(['upload' => ['required', 'file', 'max:2048', 'mimes:csv,txt']], ['upload.*' => 'Choose a CSV file of up to 2 MB.']);
        $csv = (string) $this->upload->get();

        if (! mb_check_encoding($csv, 'UTF-8')) {
            $this->addError('file', 'This file is not saved as UTF-8. In Excel, choose “CSV UTF-8” when you save it.');

            return;
        }

        $read = $bank->readFile(Auth::user(), $this->std(), $this->shown(), $csv);
        $this->problems = $read['errors'];

        if ($read['errors'] === []) {
            [$this->checked, $this->ready] = [$csv, count($read['rows'])];
        }
    }

    public function import(QuestionBankService $bank): void
    {
        abort_if($this->checked === '', 422);
        $count = $bank->import(Auth::user(), $this->std(), $this->shown(), $this->checked);
        $this->reset(['checked', 'ready', 'problems', 'upload']);
        $this->flash = $count.' '.Str::plural('question', $count).' added.'.(app(ExamAccessService::class)->canSet(Auth::user()) ? '' : ' Students can get them once the paper-setting team has approved them.');
    }

    public function with(QuestionBankService $bank): array
    {
        $this->allowed();
        $chapters = $this->chapters();
        $mine = $bank->visibleTo(Auth::user());
        $team = app(ExamAccessService::class)->canSet(Auth::user());
        $list = (clone $mine)->whereIn('exam_topic_id', $chapters->modelKeys())
            ->when($chapters->contains('id', (int) $this->chapter), fn ($q) => $q->where('exam_topic_id', (int) $this->chapter));

        return [
            'team' => $team,
            'subjects' => $this->subjects(),
            'shown' => $this->shown(),
            'chapters' => $chapters,
            'counts' => $team ? $bank->counts($chapters->modelKeys()) : collect(),
            'waitingIn' => $team ? ExamQuestion::whereIn('exam_topic_id', $chapters->modelKeys())->where('bank_status', 'waiting')
                ->groupBy('exam_topic_id')->selectRaw('exam_topic_id, count(*) as n')->toBase()->pluck('n', 'exam_topic_id') : collect(),
            'perStatus' => (clone $list)->groupBy('bank_status')->selectRaw('bank_status, count(*) as n')->toBase()->pluck('n', 'bank_status'),
            // Where questions wait, so the team finds them without opening every subject.
            'waiting' => $team ? ExamQuestion::where('exam_questions.bank_status', 'waiting')->join('exam_topics', 'exam_topics.id', '=', 'exam_questions.exam_topic_id')
                ->groupBy('exam_topics.standard', 'exam_topics.subject')->orderBy('exam_topics.standard')->orderBy('exam_topics.subject')
                ->selectRaw('exam_topics.standard, exam_topics.subject, count(*) as n')->toBase()->get() : collect(),
            'questions' => $list->when(isset(QuestionBankService::STATUSES[$this->status]), fn ($q) => $q->where('bank_status', $this->status))
                ->with(['options', 'chapter:id,name'])->withExists(['given as used'])->latest('id')->paginate(20),
            'parts' => $this->topicId === '' ? collect() : (clone $mine)->where('exam_topic_id', (int) $this->topicId)->whereNotNull('point')->distinct()->orderBy('point')->pluck('point'),
            'worth' => $this->marks === 'each' ? collect($this->options)->where('is_correct', true)->count() : (int) $this->marks,
        ];
    }
}; ?>

<div>
    <x-slot name="title">Question bank</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Question bank</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All exams</a>
        <x-erp-done :message="$flash" />

        <div class="bg-white rounded-lg shadow p-6 space-y-4">
            <p class="text-sm text-gray-700">
                @if ($team) Questions by chapter. Approve what teachers write, or add your own. A chapter with {{ QuestionBankService::ENOUGH_FOR_A_PAPER }} approved questions gives its class a paper by itself.
                @else Write questions for any chapter. The paper-setting team checks them before students get them. You see only your own questions here. @endif
            </p>
            @if ($waiting->isNotEmpty())
                <div class="bg-amber-50 border border-amber-200 rounded-lg p-4 text-sm text-amber-900">
                    <p class="font-medium mb-1">Waiting for approval</p>
                    <p class="flex flex-wrap gap-x-4 gap-y-1">@foreach ($waiting as $w) <a href="{{ route('competitive-exams.bank', ['standard' => $w->standard, 'subject' => $w->subject, 'status' => 'waiting']) }}" wire:navigate class="underline">Std {{ $w->standard }} {{ $w->subject }}: {{ $w->n }}</a> @endforeach</p>
                </div>
            @endif
            <div class="grid sm:grid-cols-3 gap-4">
                <div>
                    <label for="standard" class="block text-sm font-medium text-gray-700 mb-1">Standard</label>
                    <select wire:model.live="standard" id="standard" class="w-full rounded border-gray-300 text-sm">@foreach (CompetitiveExam::standards() as $s) <option value="{{ $s }}">Std {{ $s }}</option> @endforeach</select>
                </div>
                <div>
                    <label for="subject" class="block text-sm font-medium text-gray-700 mb-1">Subject</label>
                    <select wire:model.live="subject" id="subject" class="w-full rounded border-gray-300 text-sm">@foreach ($subjects as $s) <option value="{{ $s }}" @selected($s === $shown)>{{ $s }}</option> @endforeach</select>
                </div>
                <div>
                    <label for="chapter" class="block text-sm font-medium text-gray-700 mb-1">Chapter</label>
                    <select wire:model.live="chapter" id="chapter" class="w-full rounded border-gray-300 text-sm">
                        <option value="">All chapters</option>
                        @foreach ($chapters as $c) <option value="{{ $c->id }}">{{ $c->name }}{{ isset($waitingIn[$c->id]) ? ' ('.$waitingIn[$c->id].' waiting)' : '' }}</option> @endforeach
                    </select>
                </div>
            </div>
            @if ($chapters->isEmpty()) <p class="text-sm text-gray-600">No chapters here yet. The paper-setting team adds them on the syllabus page.</p> @endif
        </div>

        @if ($chapters->isNotEmpty())
            <form wire:submit="save" id="bank-form" style="scroll-margin-top: 6rem" x-data x-on:bank-question-opened.window="$el.scrollIntoView()" class="bg-white rounded-lg shadow p-6 space-y-5">
                <h3 class="font-semibold text-gray-900">{{ $questionId ? 'Change this question' : 'New question' }}</h3>
                <div class="grid sm:grid-cols-3 gap-4">
                    <div>
                        <label for="topicId" class="block text-sm font-medium text-gray-700 mb-1">Chapter</label>
                        <select wire:model.live="topicId" id="topicId" class="w-full rounded border-gray-300 text-sm">
                            <option value="">Choose</option>
                            @foreach ($chapters as $c) <option value="{{ $c->id }}">{{ $c->name }}</option> @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('exam_topic_id')" class="mt-2" />
                    </div>
                    <div>
                        <label for="point" class="block text-sm font-medium text-gray-700 mb-1">Part of the chapter (optional)</label>
                        <input type="text" wire:model="point" id="point" list="parts" maxlength="80" aria-describedby="point-hint" class="w-full rounded border-gray-300 text-sm">
                        <datalist id="parts">@foreach ($parts as $p) <option value="{{ $p }}"></option> @endforeach</datalist>
                        <p id="point-hint" class="text-xs text-gray-600 mt-1">Such as “Adding fractions”. A student who misses it gets another question on the same part.</p>
                        <x-input-error :messages="$errors->get('point')" class="mt-2" />
                    </div>
                    <fieldset>
                        <legend class="block text-sm font-medium text-gray-700 mb-1">Level</legend>
                        <div class="flex flex-wrap gap-4 pt-2">@foreach (ExamQuestion::LEVELS as $value => $name) <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model="level" name="level" value="{{ $value }}" class="text-indigo-600"> {{ $name }}</label> @endforeach</div>
                        <x-input-error :messages="$errors->get('level')" class="mt-2" />
                    </fieldset>
                </div>

                <div>
                    <label for="question" class="block text-sm font-medium text-gray-700 mb-1">Question</label>
                    <textarea wire:model="question" id="question" rows="3" maxlength="2000" class="w-full rounded border-gray-300 text-sm"></textarea>
                    <x-input-error :messages="$errors->get('question')" class="mt-2" />
                </div>

                <fieldset>
                    <legend class="text-sm font-medium text-gray-700 mb-2">Which options are right?</legend>
                    <div class="flex flex-wrap gap-x-6 gap-y-2">
                        @foreach (['one' => 'One option', 'several' => 'Two or more options', 'none' => 'No option is right'] as $value => $name)
                            <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model.live="answer" name="answer" value="{{ $value }}" class="text-indigo-600"> {{ $name }}</label>
                        @endforeach
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="text-sm font-medium text-gray-700 mb-2">Options{{ $answer === 'none' ? '' : ($answer === 'one' ? ': mark the right one' : ': tick every right one') }}</legend>
                    <div class="space-y-3">
                        @foreach ($options as $i => $option)
                            @php $letter = chr(65 + $i); @endphp
                            <div wire:key="option-{{ $answer }}-{{ $i }}">
                                <div class="flex items-center gap-3">
                                    <span class="text-sm font-medium text-gray-700 w-4">{{ $letter }}</span>
                                    <input type="text" wire:model="options.{{ $i }}.text" id="option-{{ $i }}" aria-label="Option {{ $letter }}" maxlength="500" class="flex-1 min-w-0 rounded border-gray-300 text-sm">
                                    @if ($answer === 'one')
                                        <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model="right" name="right" value="{{ $i }}" aria-label="Option {{ $letter }} is right" class="text-indigo-600"> Right</label>
                                    @elseif ($answer === 'several')
                                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="options.{{ $i }}.is_correct" aria-label="Option {{ $letter }} is right" class="rounded text-indigo-600"> Right</label>
                                    @endif
                                </div>
                                <x-input-error :messages="$errors->get('options.'.$i.'.text')" class="mt-1" />
                            </div>
                        @endforeach
                    </div>
                    <div class="flex gap-4 mt-3 text-sm">
                        @if (count($options) < QuestionBankService::OPTIONS[1]) <button type="button" wire:click="addOption" class="text-indigo-600 hover:underline">Add an option</button> @endif
                        @if (count($options) > QuestionBankService::OPTIONS[0]) <button type="button" wire:click="removeOption" class="text-gray-600 hover:underline">Remove the last option</button> @endif
                    </div>
                    <x-input-error :messages="$errors->get('options')" class="mt-2" />
                    @if ($answer === 'none') <p class="text-sm text-gray-600 mt-2">Students choose “None of these is correct” to answer this.</p> @endif
                </fieldset>

                <div class="grid sm:grid-cols-2 gap-4 items-start">
                    <div>
                        <label for="marks" class="block text-sm font-medium text-gray-700 mb-1">Marks</label>
                        <select wire:model.live="marks" id="marks" class="w-full rounded border-gray-300 text-sm">
                            @if ($answer === 'several') <option value="each">1 mark for each right option</option> @endif
                            @foreach (QuestionBankService::MARKS as $m) <option value="{{ $m }}">{{ $m }} {{ Str::plural('mark', (int) $m) }} for the question</option> @endforeach
                        </select>
                        <p class="text-xs text-gray-600 mt-1">@if ($answer === 'several') {{ $worth }} {{ Str::plural('mark', $worth) }} in all, shared equally by the right options. @else A right answer earns all of it. @endif</p>
                        <x-input-error :messages="$errors->get('marks')" class="mt-2" />
                    </div>
                    @if ($answer === 'several')
                        <label class="flex items-start gap-2 text-sm sm:pt-7"><input type="checkbox" wire:model="wrongCancels" class="rounded text-indigo-600 mt-0.5"> <span>A wrong tick cancels a right one, so ticking everything does not pay</span></label>
                    @endif
                </div>

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label for="description" class="block text-sm font-medium text-gray-700 mb-1">How to answer it (optional)</label>
                        <textarea wire:model="description" id="description" rows="2" maxlength="1000" class="w-full rounded border-gray-300 text-sm"></textarea>
                        <p class="text-xs text-gray-600 mt-1">Students see this with the question.</p>
                        <x-input-error :messages="$errors->get('description')" class="mt-2" />
                    </div>
                    <div>
                        <label for="explanation" class="block text-sm font-medium text-gray-700 mb-1">Why it is right (optional)</label>
                        <textarea wire:model="explanation" id="explanation" rows="2" maxlength="2000" class="w-full rounded border-gray-300 text-sm"></textarea>
                        <p class="text-xs text-gray-600 mt-1">Shown after the exam. Do not name option letters: each student sees them in a different order.</p>
                        <x-input-error :messages="$errors->get('explanation')" class="mt-2" />
                    </div>
                </div>
                <div class="flex flex-wrap gap-3">
                    <x-erp-button wire:loading.attr="disabled" wire:target="save">{{ $questionId ? 'Save changes' : 'Save and write the next one' }}</x-erp-button>
                    @if ($questionId) <x-erp-button type="button" quiet wire:click="blank">Cancel</x-erp-button> @endif
                </div>
            </form>

            <details class="bg-white rounded-lg shadow p-6" @if ($problems !== [] || $ready > 0 || $errors->hasAny(['file', 'upload'])) open @endif>
                <summary class="font-semibold text-gray-900 cursor-pointer">Add many questions from a file</summary>
                <div class="space-y-4 mt-4">
                    <p class="text-sm text-gray-700">Download the template, fill in one question per row with Excel or Google Sheets, and save it as CSV UTF-8. It is for Std {{ $standard }} {{ $shown }}. Up to {{ QuestionBankService::MAX_ROWS }} questions at a time, and nothing is saved until every row is right.</p>
                    <ul class="list-disc ps-5 text-sm text-gray-600 space-y-1">
                        <li><strong>level</strong>: easy, medium or hard</li>
                        <li><strong>correct</strong>: the letters of the right options, such as A or A,C. Write none if no option is right</li>
                        <li><strong>marks</strong>: each for 1 mark per right option, or 1 to 5 for the whole question</li>
                        <li><strong>wrong_tick</strong>: cancels or nothing. It counts only where two or more options are right</li>
                    </ul>
                    <x-erp-button type="button" quiet wire:click="template">Download the template</x-erp-button>
                    <form wire:submit="check" class="space-y-3">
                        <label for="upload" class="block text-sm font-medium text-gray-700">Filled-in template</label>
                        <input type="file" wire:model="upload" id="upload" accept=".csv,text/csv" class="w-full text-sm">
                        <x-input-error :messages="[...$errors->get('file'), ...$errors->get('upload')]" />
                        <x-erp-button wire:loading.attr="disabled" wire:target="upload,check">Check the rows</x-erp-button>
                    </form>
                    @if ($problems !== [])
                        <div role="alert" class="overflow-x-auto">
                            <p class="text-sm font-medium text-red-600 mb-2">Correct these rows, then check the file again. Nothing is saved.</p>
                            <table class="w-full text-sm text-left">
                                <thead class="text-gray-600 border-b"><tr>@foreach (['Row', 'Question', 'Problem'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                                <tbody>@foreach ($problems as $p) <tr class="border-b last:border-0"><td class="py-2 pr-4">{{ $p['row'] }}</td><td class="py-2 pr-4">{{ $p['name'] }}</td><td class="py-2 pr-4">{{ $p['problem'] }}</td></tr> @endforeach</tbody>
                            </table>
                        </div>
                    @endif
                    @if ($ready > 0) <x-erp-button type="button" wire:click="import" wire:loading.attr="disabled" wire:target="import">Add {{ $ready }} {{ Str::plural('question', $ready) }}</x-erp-button> @endif
                </div>
            </details>
        @endif

        @if ($team && $chapters->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900 mb-1">Approved questions by level</h3>
                <p class="text-sm text-gray-600 mb-4">The exam can only get harder or easier if a chapter has questions at every level. About 10 at each level is a good start.</p>
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr><th scope="col" class="py-2 pr-4">Chapter</th>@foreach (ExamQuestion::LEVELS as $name) <th scope="col" class="py-2 pr-4 text-right">{{ $name }}</th> @endforeach</tr></thead>
                    <tbody>
                        @foreach ($chapters as $c)
                            <tr wire:key="count-{{ $c->id }}" class="border-b last:border-0"><th scope="row" class="py-2 pr-4 font-normal">{{ $c->name }}</th>@foreach (ExamQuestion::LEVELS as $value => $name) <td class="py-2 pr-4 text-right tabular-nums">{{ $counts[$c->id][$value] ?? 0 }}</td> @endforeach</tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="bg-white rounded-lg shadow p-6">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                <h3 class="font-semibold text-gray-900">{{ $team ? 'Questions' : 'Your questions' }}</h3>
                <select wire:model.live="status" aria-label="Show questions" class="rounded border-gray-300 text-sm">
                    <option value="">All ({{ $perStatus->sum() }})</option>
                    @foreach (QuestionBankService::STATUSES as $key => $name) <option value="{{ $key }}">{{ $name }} ({{ $perStatus[$key] ?? 0 }})</option> @endforeach
                </select>
            </div>
            @if ($team)
                @php
                    $toApprove = $chapters->contains('id', (int) $chapter) ? $questions->getCollection()->where('bank_status', 'waiting')->modelKeys() : [];
                    $left = count($toApprove) ? (int) ($waitingIn[(int) $chapter] ?? 0) - count($toApprove) : 0;
                @endphp
                @if (count($toApprove))
                    <div wire:key="approve-shown-{{ $chapter }}-{{ implode('-', $toApprove) }}" class="flex flex-wrap items-center gap-3 bg-amber-50 border border-amber-200 rounded-lg p-4 mb-2">
                        <p class="flex-1 min-w-48 text-sm text-amber-900">Read the waiting questions below, then approve them together. Change, send back or delete any that is not right first.@if ($left > 0) {{ $left }} more in this chapter will be left waiting.@endif</p>
                        <x-erp-button type="button" wire:click="approveShown({{ json_encode($toApprove) }})" wire:loading.attr="disabled" wire:target="approveShown"
                            wire:confirm="Approve {{ count($toApprove) }} {{ Str::plural('question', count($toApprove)) }}? Students can get them from now on.">Approve {{ count($toApprove) }} shown here</x-erp-button>
                    </div>
                @elseif (! $chapters->contains('id', (int) $chapter) && $waitingIn->isNotEmpty())
                    <p class="text-sm text-gray-600 mb-2">To approve a whole chapter at once, choose it under Chapter.</p>
                @endif
            @endif

            @forelse ($questions as $q)
                <div wire:key="bank-{{ $q->id }}" class="py-4 border-b last:border-0 text-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="flex-1 min-w-48">
                            <p class="font-medium text-gray-900 whitespace-pre-line">{{ $q->question_text }}</p>
                            <p class="text-xs text-gray-600 mt-1">{{ $q->chapter->name }}{{ $q->point ? ', '.$q->point : '' }} &middot; {{ ExamQuestion::LEVELS[$q->difficulty] }} &middot; {{ (float) $q->marks }} {{ Str::plural('mark', (float) $q->marks) }} &middot; {{ QuestionBankService::STATUSES[$q->bank_status] }}</p>
                            @if ($q->review_note) <p class="text-amber-900 mt-1">To change: {{ $q->review_note }}</p> @endif
                        </div>
                        <div class="flex flex-wrap gap-3">
                            @if ($team && in_array($q->bank_status, ['waiting', 'returned', 'retired'], true)) <button type="button" wire:click="approve({{ $q->id }})" class="text-indigo-600 hover:underline">Approve</button> @endif
                            @if ($team && $q->bank_status === 'waiting') <button type="button" wire:click="askReturn({{ $q->id }})" class="text-indigo-600 hover:underline">Send back</button> @endif
                            @if (! $q->used && ($team || $q->bank_status !== 'approved'))
                                <button type="button" wire:click="edit({{ $q->id }})" class="text-indigo-600 hover:underline">Change</button>
                                <button type="button" wire:click="delete({{ $q->id }})" wire:confirm="Delete this question? This cannot be undone." class="text-red-600 hover:underline">Delete</button>
                            @endif
                            @if ($team && $q->bank_status === 'approved') <button type="button" wire:click="retire({{ $q->id }})" class="text-gray-600 hover:underline">Take out</button> @endif
                        </div>
                    </div>
                    <ul class="mt-2 grid sm:grid-cols-2 gap-x-6 gap-y-1">
                        @foreach ($q->options as $o) <li class="{{ $o->is_correct ? 'text-green-800 font-medium' : 'text-gray-600' }}">{{ $o->letter() }}. {{ $o->option_text }} <span class="text-xs">({{ $o->is_correct ? 'right, ' : '' }}{{ (float) $o->marks }})</span></li> @endforeach
                        @if ($q->none_correct) <li class="text-green-800 font-medium">None of these is correct <span class="text-xs">(right, {{ (float) $q->marks }})</span></li> @endif
                    </ul>
                    @if ($returning === $q->id)
                        <form wire:submit="sendBack" class="mt-3 flex flex-wrap items-end gap-3">
                            <div class="flex-1 min-w-48"><x-erp-field label="What has to change?" name="note" maxlength="300" /></div>
                            <x-erp-button>Send back</x-erp-button>
                            <x-erp-button type="button" quiet wire:click="$set('returning', null)">Cancel</x-erp-button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="text-sm text-gray-600">No questions here yet.</p>
            @endforelse
            <div class="mt-4">{{ $questions->links() }}</div>
        </div>
    </div>
</div>
