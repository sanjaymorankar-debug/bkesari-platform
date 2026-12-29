<?php

use App\Models\School;
use App\Services\SchoolErpAccess;
use App\Services\StudentAccountService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/** Adding many students from a CSV file. Checked first, then all rows or none. */
new #[Layout('layouts.app')] class extends Component
{
    use WithFileUploads;

    #[Locked]
    public School $school;

    public $upload = null;

    public string $text = '';

    /** The rows that were checked, so what is imported is what was shown. */
    #[Locked]
    public string $checked = '';

    #[Locked]
    public int $ready = 0;

    #[Locked]
    public array $problems = [];

    #[Locked]
    public array $sample = [];

    public bool $notTheSameChild = false;

    public string $flash = '';

    public function mount(School $school): void
    {
        $this->school = $school;
        abort_unless(app(SchoolErpAccess::class)->manages(Auth::user(), $school->id), 403, 'Only this school’s management can import students.');
    }

    public function check(StudentAccountService $accounts): void
    {
        $this->reset(['checked', 'ready', 'problems', 'sample', 'flash']);
        $this->validate(['upload' => ['nullable', 'file', 'max:1024', 'mimes:csv,txt'], 'text' => ['nullable', 'string', 'max:500000']]);
        $csv = $this->upload ? (string) $this->upload->get() : $this->text;

        if (! mb_check_encoding($csv, 'UTF-8')) {
            $this->addError('file', 'This file is not saved as UTF-8. In Excel, choose “CSV UTF-8” when you save it.');

            return;
        }

        $read = $accounts->readFile(Auth::user(), $this->school->id, $csv, $this->notTheSameChild);
        $this->problems = array_slice($read['errors'], 0, 300);

        if ($read['errors'] === []) {
            $this->checked = $csv;
            $this->ready = count($read['rows']);
            $this->sample = array_map(fn (array $r): array => [$r['admission_no'], $r['full_name'], $r['class']], array_slice($read['rows'], 0, 10));
        }
    }

    public function import(StudentAccountService $accounts): void
    {
        abort_if($this->checked === '', 422);
        $count = $accounts->import(Auth::user(), $this->school->id, $this->checked, $this->notTheSameChild);
        $this->reset(['checked', 'ready', 'problems', 'sample', 'text', 'upload']);
        $this->flash = $count === 1 ? '1 student added.' : "{$count} students added. Open a class to make their sign-ins.";
    }

    public function with(): array
    {
        return ['columns' => StudentAccountService::COLUMNS, 'max' => StudentAccountService::MAX_ROWS];
    }
}; ?>

<div>
    <x-slot name="title">Import students</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Import students — {{ $school->name }}</h2></x-slot>
    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('school-erp.classes', $school) }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All classes</a>
        <x-erp-done :message="$flash" />
        <form wire:submit="check" class="bg-white rounded-lg shadow p-6 space-y-4">
            <p class="text-sm text-gray-700">Save your list as a CSV file. The first row must have these names, in any order:</p>
            <p class="text-sm font-mono break-all">{{ implode(',', $columns) }}</p>
            <p class="text-sm text-gray-600">Division, roll number and email can be left empty. Up to {{ $max }} students at a time. Do not include Aadhaar numbers. Every row is checked first, and nothing is saved until all are right.</p>
            <x-input-error :messages="[...$errors->get('file'), ...$errors->get('upload'), ...$errors->get('text')]" />
            <div>
                <label for="upload" class="block text-sm font-medium text-gray-700 mb-1">CSV file</label>
                <input type="file" wire:model="upload" id="upload" accept=".csv,text/csv" class="w-full text-sm">
            </div>
            <div>
                <label for="text" class="block text-sm font-medium text-gray-700 mb-1">Or paste the rows here</label>
                <textarea wire:model="text" id="text" rows="5" class="w-full rounded border-gray-300 text-sm"></textarea>
            </div>
            <label class="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" wire:model="notTheSameChild" class="rounded border-gray-300"> I have checked every child with the same name and date of birth: they are different children</label>
            <x-erp-button wire:loading.attr="disabled" wire:target="upload,check">Check the rows</x-erp-button>
        </form>

        @if ($problems !== [])
            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto" role="alert">
                <h3 class="font-semibold text-gray-900 mb-1">Correct these rows</h3>
                <p class="text-sm text-gray-600 mb-4">Nothing is saved. Correct the file and check it again.</p>
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Row', 'Student', 'Problem'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>@foreach ($problems as $p) <tr class="border-b last:border-0"><td class="py-2 pr-4">{{ $p['row'] }}</td><td class="py-2 pr-4">{{ $p['name'] }}</td><td class="py-2 pr-4">{{ $p['problem'] }}</td></tr> @endforeach</tbody>
                </table>
            </div>
        @endif

        @if ($ready > 0)
            <div class="bg-white rounded-lg shadow p-6 space-y-4 overflow-x-auto">
                <h3 class="font-semibold text-gray-900">{{ $ready }} {{ Str::plural('student', $ready) }} ready to add</h3>
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Admission no.', 'Name', 'Class'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>@foreach ($sample as $r) <tr class="border-b last:border-0">@foreach ($r as $c) <td class="py-2 pr-4">{{ $c }}</td> @endforeach</tr> @endforeach</tbody>
                </table>
                @if ($ready > count($sample)) <p class="text-sm text-gray-600">Showing the first {{ count($sample) }}.</p> @endif
                <x-erp-button type="button" wire:click="import" wire:loading.attr="disabled" wire:target="import">Add {{ $ready }} {{ Str::plural('student', $ready) }}</x-erp-button>
            </div>
        @endif
    </div>
</div>
