<?php

use App\Models\School;
use App\Models\SchoolNotice;
use App\Rules\NoAadhaar;
use App\Services\SchoolErpAccess;
use App\Services\SchoolNoticeService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** A school's notices, and writing one. */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Locked]
    public School $school;

    /** The notice that is open. */
    #[Url]
    public string $notice = '';

    public string $noticeTitle = '';

    public string $noticeBody = '';

    public string $audience = '';

    public string $noticeClass = '';

    public string $showFrom = '';

    public string $flash = '';

    public function mount(School $school, SchoolNoticeService $notices): void
    {
        $this->school = $school;
        abort_unless(in_array($school->id, $notices->schoolIds(Auth::user()), true), 403, 'These notices are for the school’s staff and families.');
        $this->showFrom = SchoolErpAccess::today();
        $this->notice === '' || $this->open((int) $this->notice, $notices);
    }

    public function open(int $id, SchoolNoticeService $notices): void
    {
        $found = $id === 0 ? null : $notices->visibleTo(Auth::user(), $this->school->id)->find($id);
        $this->notice = (string) $found?->id;
        $found === null || $notices->markRead(Auth::user(), $found);
    }

    public function write(SchoolNoticeService $notices): void
    {
        $access = app(SchoolErpAccess::class);

        if (! $access->manages(Auth::user(), $this->school->id)) {
            $this->audience = 'class';
        }

        $v = $this->validate([
            'noticeTitle' => ['required', 'string', 'min:3', 'max:120', new NoAadhaar], 'noticeBody' => ['required', 'string', 'min:3', 'max:4000', new NoAadhaar],
            'audience' => ['required', 'in:'.implode(',', array_keys(SchoolNotice::AUDIENCES))],
            'noticeClass' => ['nullable', 'required_if:audience,class', 'integer'], 'showFrom' => ['required', 'date_format:Y-m-d'],
        ], ['noticeClass.required_if' => 'Choose the class.', 'audience.required' => 'Choose who sees it.'], ['noticeTitle' => 'title', 'noticeBody' => 'notice', 'showFrom' => 'date']);
        $class = $v['audience'] === 'class' ? $access->classesFor(Auth::user(), $this->school->id)->findOrFail((int) $v['noticeClass']) : null;
        $notices->write(Auth::user(), $this->school->id, trim($v['noticeTitle']), trim($v['noticeBody']), $v['audience'], $class, $v['showFrom']);
        $this->reset(['noticeTitle', 'noticeBody', 'audience', 'noticeClass']);
        $this->flash = $v['showFrom'] > SchoolErpAccess::today() ? 'Notice saved. It appears on its date.' : 'Notice sent.';
    }

    public function withdraw(int $id, SchoolNoticeService $notices): void
    {
        $notices->withdraw(Auth::user(), $notices->visibleTo(Auth::user(), $this->school->id)->findOrFail($id));
        $this->notice = '';
        $this->flash = 'Notice withdrawn. Nobody sees it any more.';
    }

    public function with(SchoolNoticeService $notices, SchoolErpAccess $access): array
    {
        $manages = $access->manages(Auth::user(), $this->school->id);
        $visible = fn () => $notices->visibleTo(Auth::user(), $this->school->id)->with(['schoolClass', 'writtenBy:id,name']);
        $open = $this->notice === '' ? null : $visible()->find((int) $this->notice);

        return [
            'manages' => $manages, 'openNotice' => $open,
            'canWithdraw' => $open !== null && $notices->canWithdraw(Auth::user(), $open),
            'opened' => $open !== null && $manages ? $open->reads()->where('user_id', '!=', $open->written_by_user_id)->count() : null,
            'classes' => $access->classesFor(Auth::user(), $this->school->id)->get()->sort(fn ($a, $b): int => strnatcasecmp($a->label(), $b->label()))->values(),
            'list' => $visible()->withExists(['reads as seen' => fn ($q) => $q->where('user_id', Auth::id())])->orderByDesc('show_from')->orderByDesc('id')->paginate(20),
            'audiences' => SchoolNotice::AUDIENCES, 'today' => SchoolErpAccess::today(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Notices</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Notices — {{ $school->name }}</h2></x-slot>
    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <x-erp-done :message="$flash" />

        @if ($openNotice)
            <article class="bg-white rounded-lg shadow p-6 space-y-3">
                <h3 class="font-semibold text-gray-900">{{ $openNotice->title }}</h3>
                <p class="text-xs text-gray-600">{{ $openNotice->show_from->format('j M Y') }}, {{ $openNotice->schoolClass ? 'class '.$openNotice->schoolClass->label() : $audiences[$openNotice->audience] }}@if ($openNotice->writtenBy), {{ $openNotice->writtenBy->name }}@endif @if ($opened !== null). Opened by {{ $opened }}.@endif</p>
                <p class="text-sm text-gray-700 whitespace-pre-line">{{ $openNotice->body }}</p>
                <x-erp-button type="button" quiet wire:click="open(0)">Close</x-erp-button>
                @if ($canWithdraw) <button type="button" wire:click="withdraw({{ $openNotice->id }})" wire:confirm="Withdraw this notice? Nobody will see it after this." class="text-xs text-red-600 hover:underline">Withdraw this notice</button> @endif
            </article>
        @endif

        <div class="bg-white rounded-lg shadow p-6">
            @forelse ($list as $n)
                <div wire:key="notice-{{ $n->id }}" class="flex items-center justify-between gap-3 py-2 border-b last:border-0 text-sm">
                    <div><button type="button" wire:click="open({{ $n->id }})" class="text-indigo-600 hover:underline text-left">{{ $n->title }}</button>
                        <p class="text-xs text-gray-600">{{ $n->show_from->format('j M Y') }}, {{ $n->schoolClass ? 'class '.$n->schoolClass->label() : $audiences[$n->audience] }}</p></div>
                    <span class="text-xs">{{ $n->show_from->toDateString() > $today ? 'Not shown yet' : ($n->seen || $n->written_by_user_id === Auth::id() ? '' : 'New') }}</span>
                </div>
            @empty
                <p class="text-sm text-gray-600">No notices yet.</p>
            @endforelse
            <div class="mt-4">{{ $list->links() }}</div>
        </div>

        @if ($manages || $classes->isNotEmpty())
            <form wire:submit="write" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Write a notice</h3>
                <x-erp-field label="Title" name="noticeTitle" maxlength="120" />
                <div>
                    <label for="noticeBody" class="block text-sm font-medium text-gray-700 mb-1">Notice</label>
                    <textarea wire:model="noticeBody" id="noticeBody" rows="4" maxlength="4000" class="w-full rounded border-gray-300 text-sm"></textarea>
                    <x-input-error :messages="$errors->get('noticeBody')" class="mt-2" />
                </div>
                <div class="grid sm:grid-cols-3 gap-4">
                    @if ($manages) <x-erp-field label="Who sees it" name="audience" type="select"><option value="">Choose</option>@foreach ($audiences as $k => $a) <option value="{{ $k }}">{{ $a }}</option> @endforeach</x-erp-field> @endif
                    <x-erp-field :label="$manages ? 'Class (only for one class)' : 'Class'" name="noticeClass" type="select"><option value="">Choose</option>@foreach ($classes as $c) <option value="{{ $c->id }}">{{ $c->label() }}</option> @endforeach</x-erp-field>
                    <x-erp-field label="Show from" name="showFrom" type="date" />
                </div>
                <x-erp-button>Send notice</x-erp-button>
            </form>
        @endif
    </div>
</div>
