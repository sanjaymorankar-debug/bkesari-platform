<?php

use App\Models\SchoolReportCard;
use App\Services\SchoolErpAccess;
use App\Services\SchoolReportCardEmailService;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** One report card, as it stood when it was published or corrected. */
new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public SchoolReportCard $card;

    public string $flash = '';

    public function mount(SchoolReportCard $card): void
    {
        $this->card = $card;
        $this->authorizeViewer();
    }

    private function authorizeViewer(): void
    {
        abort_unless(app(SchoolErpAccess::class)->canViewStudent(Auth::user(), $this->card->student_user_id, $this->card->exam->schoolClass->school_id), 404);
    }

    /** A guardian asks for this card at their own address, and only there. */
    public function emailCard(SchoolReportCardEmailService $emails): void
    {
        $this->authorizeViewer();
        abort_unless($emails->isGuardianOf(Auth::user(), $this->card), 403, 'Only a guardian can have the report card emailed.');

        $sent = false;
        $allowed = RateLimiter::attempt('school-report:'.Auth::id(), 5, function () use ($emails, &$sent): void {
            $sent = $emails->resend($this->card, Auth::user());
        }, 3600);

        $this->flash = match (true) {
            ! $allowed => 'You have asked for several emails already. Try again in an hour.',
            $sent => 'Report card sent to '.Auth::user()->email.'.',
            default => 'The email could not be sent. The full report card is on this page.',
        };
    }

    public function with(): array
    {
        $this->authorizeViewer();

        return [
            'body' => $this->card->body,
            'canEmail' => app(SchoolReportCardEmailService::class)->isGuardianOf(Auth::user(), $this->card),
            'versions' => SchoolReportCard::where('school_exam_id', $this->card->school_exam_id)->where('student_user_id', $this->card->student_user_id)->orderBy('version')->get(['id', 'version', 'created_at']),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Report card</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Report card — {{ $body['student'] }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($card->version < $versions->last()->version)
            <div class="bg-white rounded-lg shadow p-6 text-sm">This is an earlier version. <a href="{{ route('school-erp.report-card', $versions->last()) }}" wire:navigate class="text-indigo-600 hover:underline">Open the corrected report card</a>.</div>
        @endif

        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            <h3 class="font-semibold text-gray-900">{{ $body['exam'] }}, {{ $body['year'] }}</h3>
            <p class="text-sm text-gray-600 mb-4">{{ $body['school'] }}. Class {{ $body['class'] }}, roll number {{ $body['roll_no'] }}.
                Attendance: {{ $body['attendance']['percent'] === null ? 'not taken' : $body['attendance']['attended'].' of '.$body['attendance']['total'].' days' }}.</p>
            <table class="w-full text-sm text-left">
                <thead class="text-gray-600 border-b"><tr>@foreach (['Subject', 'Marks', 'Total', 'Grade'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                <tbody>
                    @foreach ($body['lines'] as $line)
                        <tr class="border-b last:border-0">
                            <th scope="row" class="py-2 pr-4 font-normal">{{ $line['subject'] }}</th>
                            <td class="py-2 pr-4">{{ collect($line['groups'])->map(fn ($g) => $g['label'].' '.$g['marks'].' of '.$g['out'])->join(', ') }}</td>
                            <td class="py-2 pr-4">{{ $line['total'] }} of 100</td>
                            <td class="py-2 pr-4">{{ $line['grade'] }}@unless ($line['passed']) (needs support)@endunless</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($body['remark'])
                <h3 class="font-semibold text-gray-900 mt-6 mb-1">Class teacher’s remarks</h3>
                <p class="text-sm text-gray-700">{{ $body['remark'] }}</p>
            @endif
            <p class="text-xs text-gray-600 mt-6">Rules used: {{ collect($body['lines'])->pluck('rule')->unique()->join('; ') }}.@if ($body['corrected']) {{ $body['corrected'] }}.@endif Grades are not ranks.</p>
        </div>

        @if ($canEmail)
            <div class="flex flex-wrap items-center gap-4">
                <button type="button" wire:click="emailCard" wire:loading.attr="disabled" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Email this to me</button>
                @if ($flash) <p role="status" aria-live="polite" class="text-sm text-gray-700">{{ $flash }}</p> @endif
            </div>
        @endif

        @if ($versions->count() > 1)
            <p class="text-sm text-gray-600">Versions: @foreach ($versions as $v) <a href="{{ route('school-erp.report-card', $v) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $v->version }} ({{ $v->created_at->timezone('Asia/Kolkata')->format('j M Y') }})</a>{{ $loop->last ? '' : ', ' }}@endforeach</p>
        @endif
    </div>
</div>
