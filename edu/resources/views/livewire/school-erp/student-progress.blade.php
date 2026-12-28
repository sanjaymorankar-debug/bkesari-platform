<?php

use App\Models\School;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ProgressReportService;
use App\Services\SchoolErpAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** One student, every subject, every chapter: for the student, their guardians, their teachers and management. */
new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public School $school;

    #[Locked]
    public User $student;

    public function mount(School $school, User $student): void
    {
        $this->school = $school;
        $this->student = $student;
        $this->authorizeViewer();
    }

    private function authorizeViewer(): void
    {
        abort_unless(app(SchoolErpAccess::class)->canViewStudent(Auth::user(), $this->student->id, $this->school->id), 404);
    }

    public function with(ProgressReportService $reports, SchoolErpAccess $access, AttendanceService $attendance): array
    {
        $this->authorizeViewer();
        $class = $access->currentClass($this->student->id, $this->school->id);

        return ['schoolClass' => $class, 'subjects' => $class ? $reports->student($this->student, $class) : collect(), 'attendance' => $attendance->summary($this->student->id, $this->school->id)];
    }
}; ?>

<div>
    <x-slot name="title">Progress report</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Progress report: {{ $student->name }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-3" data-noprint>
            <a href="{{ route('school-erp.student', [$school, $student]) }}" wire:navigate class="text-sm text-indigo-600 hover:underline">School record</a>
            <x-erp-button type="button" quiet x-data x-on:click="window.print()">Print or save</x-erp-button>
        </div>

        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            <p class="text-sm text-gray-600 mb-4">{{ $school->name }}{{ $schoolClass ? ', class '.$schoolClass->label() : '' }}, {{ now('Asia/Kolkata')->format('j M Y') }}.@if ($attendance['percent'] !== null) Attendance {{ $attendance['percent'] }}%.@endif</p>
            @if ($subjects->isEmpty())
                <p class="text-sm text-gray-600">Nothing to show yet.</p>
            @else
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Subject', 'Papers answered', 'Chapter papers', 'Full papers', 'Go over again'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>
                        @foreach ($subjects as $s)
                            <tr class="border-b last:border-0 align-top">
                                <th scope="row" class="py-2 pr-4 font-normal text-gray-900">{{ $s['subject'] }}<br><span class="text-gray-600">{{ $s['teacher'] }}</span></th>
                                <td class="py-2 pr-4 tabular-nums">{{ $s['answered'] }} of {{ $s['given'] }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ $s['average'] === null ? '—' : $s['average'].'%' }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ $s['fullPapers'] === null ? '—' : $s['fullPapers'].'%' }}</td>
                                <td class="py-2 pr-4">{{ $s['again']->join(', ') ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        @foreach ($subjects->filter(fn ($s) => $s['chapters']->isNotEmpty()) as $s)
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-3">{{ $s['subject'] }}, chapter by chapter</h3>
                <ul class="text-sm space-y-3">
                    @foreach ($s['chapters'] as $c)
                        <li>
                            <div class="flex justify-between gap-4">
                                @if ($c['attempt']) <a href="{{ route('competitive-exams.result', $c['attempt']) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $c['chapter'] }}</a> @else <span class="text-gray-900">{{ $c['chapter'] }}</span> @endif
                                <span class="tabular-nums text-gray-700">{{ $c['percent'] === null ? 'Not answered' : $c['percent'].'%' }}</span>
                            </div>
                            <div class="h-2 bg-gray-200 rounded-full mt-1" aria-hidden="true"><div class="h-2 bg-indigo-600 rounded-full" style="width: {{ $c['percent'] ?? 0 }}%"></div></div>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>
</div>
