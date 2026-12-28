<?php

use App\Models\AnonymousIdentity;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\SchoolStaff;
use App\Models\User;
use App\Notifications\ComplaintStatusChanged;
use App\Services\ComplaintLadder;
use App\Services\IdentityResolutionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    public Complaint $complaint;
    public string $responseMessage = '';
    public string $confirmChoice = '';
    public string $identityReason = '';
    public ?string $revealedName = null;
    public ?string $revealedEmail = null;

    public string $officerAction = '';

    public string $reviewNote = '';

    public function mount(Complaint $complaint): void
    {
        Gate::authorize('view', $complaint);
        $this->complaint = $complaint->load(['school', 'category', 'evidence', 'responses.responder', 'statusHistory', 'resolution']);
    }

    /**
     * Hard gate lives in IdentityResolutionService itself (throws without a
     * reason) — this UI just surfaces that requirement. Every reveal is
     * logged to identity_access_logs regardless of how it's triggered.
     */
    public function revealIdentity(): void
    {
        Gate::authorize('revealIdentity', $this->complaint);

        $this->validate(['identityReason' => ['required', 'string', 'min:10', 'max:500']], [
            'identityReason.required' => 'You must state a reason before identity can be revealed.',
            'identityReason.min' => 'Please provide a more specific reason (at least 10 characters).',
        ]);

        $user = app(IdentityResolutionService::class)->resolve(
            $this->complaint->anonymous_ref,
            'complaint-identity-reveal',
            $this->identityReason
        );

        // The vigilance team hears of every reveal, though not of the name.
        app(ComplaintLadder::class)->tellVigilance($this->complaint, "An officer asked who wrote complaint {$this->complaint->complaint_number}. Reason: {$this->identityReason}");

        $this->revealedName = $user?->name ?? 'Unknown';
        $this->revealedEmail = $user?->email;
    }

    /**
     * School responds — moves status forward but does NOT let the school
     * unilaterally close the loop; only the submitter's confirmResolution
     * action can mark it resolved (spec section T).
     */
    public function respond(): void
    {
        Gate::authorize('respond', $this->complaint);

        $this->validate(['responseMessage' => ['required', 'string', 'min:5', 'max:3000']]);

        $this->complaint->responses()->create([
            'responder_type' => 'school',
            'responder_user_id' => Auth::id(),
            'message' => $this->responseMessage,
        ]);

        $this->complaint->recordStatusChange('school_responded', Auth::id(), 'School responded.');

        AuditLog::record('complaint.responded', Auth::id(), $this->complaint, [
            'school_id' => $this->complaint->school_id,
        ]);

        $this->responseMessage = '';
        $this->complaint->refresh()->load(['responses.responder', 'statusHistory']);
        $this->notifySubmitter('The school responded to your complaint '.$this->complaint->complaint_number.'.');
    }

    public function markResolutionProposed(): void
    {
        Gate::authorize('respond', $this->complaint);

        $this->complaint->resolution()->updateOrCreate([], [
            'resolution_summary' => $this->responseMessage ?: 'School marked this complaint as addressed.',
            'confirmed_by_submitter' => 'pending',
        ]);

        $this->complaint->recordStatusChange('action_taken', Auth::id(), 'School proposed resolution — awaiting submitter confirmation.');

        AuditLog::record('complaint.resolution_proposed', Auth::id(), $this->complaint, [
            'school_id' => $this->complaint->school_id,
        ]);

        $this->complaint->refresh()->load(['resolution', 'statusHistory']);
        $this->notifySubmitter('The school proposed a resolution for complaint '.$this->complaint->complaint_number.' — please confirm whether it\'s resolved.');
    }

    /**
     * Looks up the real user behind the complaint's anonymous_ref purely to
     * deliver a notification — never surfaced to the school, which only
     * ever sees the anonymous_ref itself.
     */
    private function notifySubmitter(string $message): void
    {
        $user = AnonymousIdentity::where('anonymous_ref', $this->complaint->anonymous_ref)->first()?->user;
        $user?->notify(new ComplaintStatusChanged($this->complaint, $message));
    }

    private function notifySchoolStaff(string $message): void
    {
        $staffUserIds = SchoolStaff::where('school_id', $this->complaint->school_id)->pluck('user_id');
        User::whereIn('id', $staffUserIds)->get()->each(
            fn (User $user) => $user->notify(new ComplaintStatusChanged($this->complaint, $message))
        );
    }

    /**
     * "Was your issue actually resolved?" — the submitter, not the school,
     * has the final word (spec section T).
     */
    public function confirmResolution(): void
    {
        Gate::authorize('confirmResolution', $this->complaint);

        $this->validate(['confirmChoice' => ['required', 'in:yes,partially,no']]);

        $resolution = $this->complaint->resolution()->firstOrCreate([]);
        $resolution->update([
            'confirmed_by_submitter' => $this->confirmChoice,
            'confirmed_at' => now(),
            'escalated' => $this->confirmChoice === 'no',
        ]);

        $newStatus = match ($this->confirmChoice) {
            'yes' => 'resolved',
            'partially' => 'investigating',
            'no' => 'escalated',
        };

        // null, not Auth::id(): this transition is the submitter's, and the
        // history row must not link them to the complaint. recordStatusChange()
        // would drop it anyway — passing null says so at the call site too.
        $this->complaint->recordStatusChange($newStatus, null, 'Submitter confirmed: '.$this->confirmChoice);

        if ($newStatus === 'escalated') {
            app(ComplaintLadder::class)->moveUp($this->complaint, 'submitter');
        }

        // The submitter, not a member of staff — so no user_id and no IP go
        // into the trail (AuditLog::recordAnonymous). Logging who confirmed
        // which complaint would undo the anonymisation the complaint itself
        // is built around.
        AuditLog::recordAnonymous('complaint.resolution_confirmed', $this->complaint, [
            'anonymous_ref' => $this->complaint->anonymous_ref,
            'confirmation' => $this->confirmChoice,
            'new_status' => $newStatus,
        ]);

        $this->complaint->refresh()->load(['resolution', 'statusHistory']);
        $this->notifySchoolStaff('Complaint '.$this->complaint->complaint_number.' was marked "'.$newStatus.'" by the submitter.');
    }

    public function act(bool $finished): void
    {
        $v = $this->validate(['officerAction' => ['required', 'string', 'min:10', 'max:3000']], [], ['officerAction' => 'action']);
        app(ComplaintLadder::class)->act(Auth::user(), $this->complaint, trim($v['officerAction']), $finished);
        $this->reset('officerAction');
        $this->reload();
    }

    public function askSchool(): void
    {
        app(ComplaintLadder::class)->askSchool(Auth::user(), $this->complaint);
        $this->reload();
    }

    public function review(int $stepId, bool $enough): void
    {
        $v = $this->validate(['reviewNote' => [$enough ? 'nullable' : 'required', 'string', 'max:1000']], ['reviewNote.required' => 'Say what is missing.']);
        app(ComplaintLadder::class)->review(Auth::user(), $this->complaint->steps()->findOrFail($stepId), $enough, trim((string) $v['reviewNote']));
        $this->reset('reviewNote');
        $this->reload();
    }

    private function reload(): void
    {
        $this->complaint->refresh()->load(['school', 'category', 'evidence', 'responses.responder', 'statusHistory', 'resolution']);
    }

    public function with(): array
    {
        $ladder = app(ComplaintLadder::class);
        $steps = $this->complaint->steps()->get();

        return [
            'steps' => $steps,
            'mine' => $this->complaint->isSubmitter(Auth::id()),
            'canAct' => $ladder->canAct(Auth::user(), $this->complaint),
            'canReview' => $ladder->canReview(Auth::user(), $this->complaint),
            // The last thing an officer below did that nobody has read yet.
            'toReview' => $steps->filter(fn ($s): bool => $s->level < ComplaintLadder::TOP && $s->officers > 0 && $s->review === null && ($s->acted_at !== null || $s->left_at === null))->last(),
            'canRespond' => Gate::allows('respond', $this->complaint),
            'canConfirm' => Gate::allows('confirmResolution', $this->complaint)
                && in_array($this->complaint->status, ['action_taken', 'school_responded'], true),
            'canRevealIdentity' => Gate::allows('revealIdentity', $this->complaint),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Complaint {{ $complaint->complaint_number }}</h2>
    </x-slot>

    <div class="py-8 max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <div class="bg-white rounded-lg shadow p-6">
            <div class="flex justify-between items-start">
                <div>
                    <h3 class="font-semibold text-lg">{{ $complaint->subject }}</h3>
                    <p class="text-sm text-gray-500">{{ $complaint->school->name }} &middot; {{ $complaint->category->name }}</p>
                </div>
                <span class="text-xs font-medium px-2 py-1 rounded bg-indigo-50 text-indigo-700">{{ str_replace('_', ' ', $complaint->status) }}</span>
            </div>
            <p class="text-gray-700 text-sm mt-4 whitespace-pre-line">{{ $complaint->description }}</p>
            <p class="text-xs text-gray-400 mt-4">From an anonymous verified {{ $complaint->submitted_role }} &middot; Severity: {{ $complaint->severity }}</p>

            @if ($complaint->evidence->isNotEmpty())
                <div class="mt-4">
                    <h4 class="text-sm font-medium text-gray-700">Evidence</h4>
                    @foreach ($complaint->evidence as $evidence)
                        <a href="{{ route('complaints.evidence.download', [$complaint, $evidence]) }}" class="text-sm text-indigo-600 hover:underline block">{{ $evidence->original_filename }}</a>
                    @endforeach
                </div>
            @endif
        </div>

        <section class="bg-white rounded-lg shadow p-6" aria-labelledby="route-title">
            <h3 id="route-title" class="font-semibold text-gray-900 mb-1">Where it is</h3>
            <p class="text-sm text-gray-600 mb-4">{{ $complaint->school_can_see ? 'The school can see this complaint too.' : 'The school has not been shown this complaint.' }}</p>
            <ol class="space-y-4">
                @foreach (ComplaintLadder::LEVELS as $n => $level)
                    @php $turns = $steps->where('level', $n); $current = $complaint->level === $n && ! in_array($complaint->status, ComplaintLadder::DONE, true); @endphp
                    <li class="flex gap-3 text-sm" @if ($current) aria-current="step" @endif>
                        <span class="flex-none w-7 h-7 rounded-full flex items-center justify-center font-semibold {{ $current ? 'bg-indigo-600 text-white' : ($turns->isNotEmpty() ? 'bg-indigo-50 text-indigo-700' : 'bg-gray-100 text-gray-600') }}" aria-hidden="true">{{ $n }}</span>
                        <div class="flex-1 space-y-1">
                            <p class="font-medium text-gray-900">{{ $level['name'] }} <span class="font-normal text-gray-600">({{ $level['of'] }})</span></p>
                            @forelse ($turns as $s)
                                @if ($s->left_because === 'nobody') <p class="text-gray-600">Nobody was appointed on {{ $s->reached_at->timezone('Asia/Kolkata')->format('j M Y') }}.</p>
                                @else
                                    <p class="text-gray-600">Received {{ $s->reached_at->timezone('Asia/Kolkata')->format('j M Y') }}, last date {{ $s->due_at->timezone('Asia/Kolkata')->format('j M Y') }}.{{ $s->officers === 0 ? ' No officer is appointed yet.' : '' }}</p>
                                    @if ($s->acted_at) <p class="text-gray-700">{{ $s->acted_at->timezone('Asia/Kolkata')->format('j M Y') }}: {{ $s->action }}</p> @elseif ($s->left_at) <p class="text-gray-700">Did not write what was done.</p> @endif
                                    @if ($s->review) <p class="text-gray-700">Vigilance review: {{ $s->review === 'enough' ? 'enough was done' : 'not enough was done' }}.{{ $s->review_note ? ' '.$s->review_note : '' }}</p> @endif
                                    @if ($s->left_because) <p class="text-gray-600">Moved on {{ $s->left_at->timezone('Asia/Kolkata')->format('j M Y') }}: {{ ['time' => 'the last date passed', 'submitter' => 'the person who complained said it is not solved', 'vigilance' => 'the vigilance team was not satisfied'][$s->left_because] }}.</p> @endif
                                @endif
                            @empty
                                <p class="text-gray-600">{{ $n === ComplaintLadder::TOP ? 'Has a copy and reviews what each officer does.' : 'Not reached.' }}</p>
                            @endforelse
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>

        @if ($canAct)
            <form wire:submit="act(true)" class="bg-white rounded-lg shadow p-6 space-y-3">
                <h3 class="font-semibold text-gray-900">Your action as {{ ComplaintLadder::name($complaint->level) }}</h3>
                <p class="text-sm text-gray-600">Finish by {{ $complaint->level_due_at?->timezone('Asia/Kolkata')->format('j M Y') }}. After that it goes to the next authority. The person who complained and the vigilance team read what you write.</p>
                <label for="officerAction" class="block text-sm font-medium text-gray-700">What you did, or are doing</label>
                <textarea wire:model="officerAction" id="officerAction" rows="4" maxlength="3000" class="border-gray-300 rounded-md shadow-sm w-full"></textarea>
                <x-input-error :messages="$errors->get('officerAction')" />
                <div class="flex flex-wrap gap-3">
                    <x-primary-button>Action is taken</x-primary-button>
                    <x-secondary-button type="button" wire:click="act(false)">Still working on it</x-secondary-button>
                    @unless ($complaint->school_can_see) <x-secondary-button type="button" wire:click="askSchool" wire:confirm="Show this complaint to the school and ask for its answer? The school does not see who wrote it.">Ask the school to answer</x-secondary-button> @endunless
                </div>
            </form>
        @endif

        @if ($canReview && $toReview)
            <div class="bg-white rounded-lg shadow p-6 space-y-3">
                <h3 class="font-semibold text-gray-900">Vigilance review: {{ ComplaintLadder::name($toReview->level) }}</h3>
                <p class="text-sm text-gray-700">{{ $toReview->acted_at ? $toReview->action : 'Nothing written yet.' }}</p>
                <label for="reviewNote" class="block text-sm font-medium text-gray-700">Your note</label>
                <textarea wire:model="reviewNote" id="reviewNote" rows="2" maxlength="1000" class="border-gray-300 rounded-md shadow-sm w-full"></textarea>
                <x-input-error :messages="$errors->get('reviewNote')" />
                <div class="flex flex-wrap gap-3">
                    @if ($toReview->acted_at) <x-secondary-button type="button" wire:click="review({{ $toReview->id }}, true)">Enough was done</x-secondary-button> @endif
                    <x-primary-button type="button" wire:click="review({{ $toReview->id }}, false)">{{ $toReview->left_at ? 'Not enough was done' : 'Not enough: send it to the next authority' }}</x-primary-button>
                </div>
            </div>
        @endif

        <div class="bg-white rounded-lg shadow p-6">
            <h3 class="font-semibold text-gray-900 mb-3">Responses</h3>
            @forelse ($complaint->responses as $response)
                <div class="border-b last:border-0 py-3">
                    <p class="text-xs text-gray-400 uppercase">{{ $response->responder_type === 'school' ? 'The school' : collect(ComplaintLadder::LEVELS)->firstWhere('type', $response->responder_type)['name'] }} &middot; {{ $response->created_at->diffForHumans() }}</p>
                    <p class="text-sm text-gray-700 mt-1">{{ $response->message }}</p>
                </div>
            @empty
                <p class="text-sm text-gray-400">No response yet.</p>
            @endforelse

            @if ($canRespond)
                <div class="mt-4 border-t pt-4">
                    <x-input-label for="responseMessage" value="Respond as school" />
                    <textarea wire:model="responseMessage" id="responseMessage" rows="3" class="border-gray-300 rounded-md shadow-sm mt-1 w-full"></textarea>
                    <x-input-error :messages="$errors->get('responseMessage')" class="mt-2" />
                    <div class="flex gap-3 mt-2">
                        <x-secondary-button wire:click="respond">Send Response</x-secondary-button>
                        <x-primary-button wire:click="markResolutionProposed">Mark as Resolved (propose)</x-primary-button>
                    </div>
                </div>
            @endif
        </div>

        @if ($canConfirm)
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-2">Was your issue actually resolved?</h3>
                @if ($complaint->resolution)
                    <p class="text-sm text-gray-600 mb-3">What was done: {{ $complaint->resolution->resolution_summary }}</p>
                @endif
                <div class="flex gap-3">
                    <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model="confirmChoice" value="yes"> Yes</label>
                    <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model="confirmChoice" value="partially"> Partially</label>
                    <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model="confirmChoice" value="no"> No / Still under dispute</label>
                </div>
                <x-input-error :messages="$errors->get('confirmChoice')" class="mt-2" />
                <x-primary-button class="mt-3" wire:click="confirmResolution">Confirm</x-primary-button>
            </div>
        @endif

        @if ($canRevealIdentity)
            <div class="bg-white rounded-lg shadow p-6 border border-red-100">
                <h3 class="font-semibold text-gray-900 mb-1">Reveal Submitter Identity</h3>
                <p class="text-xs text-gray-500 mb-3">
                    Only for a complaint about a child's safety, when the law needs the family to be reached. The vigilance team is told. A reason is required and every reveal is permanently logged with your
                    name, the time, and this reason (spec section I).
                </p>

                @if ($revealedName)
                    <div class="bg-red-50 rounded p-3 text-sm">
                        <p><strong>Name:</strong> {{ $revealedName }}</p>
                        @if ($revealedEmail)
                            <p><strong>Email:</strong> {{ $revealedEmail }}</p>
                        @endif
                    </div>
                @else
                    <x-input-label for="identityReason" value="Reason for accessing identity" />
                    <textarea wire:model="identityReason" id="identityReason" rows="2" class="border-gray-300 rounded-md shadow-sm mt-1 w-full" placeholder="e.g. Investigating child-safety allegation, need to contact submitter directly"></textarea>
                    <x-input-error :messages="$errors->get('identityReason')" class="mt-2" />
                    <x-secondary-button class="mt-3" wire:click="revealIdentity">Reveal Identity</x-secondary-button>
                @endif
            </div>
        @endif

        <div class="bg-white rounded-lg shadow p-6">
            <h3 class="font-semibold text-gray-900 mb-3">Timeline</h3>
            @foreach ($complaint->statusHistory as $event)
                <div class="text-sm py-1 flex justify-between">
                    <span>{{ str_replace('_', ' ', $event->to_status) }}{{ $event->note ? ' — '.$event->note : '' }}</span>
                    <span class="text-gray-400">{{ $event->created_at->diffForHumans() }}</span>
                </div>
            @endforeach
        </div>
    </div>
</div>
