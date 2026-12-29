<?php

use App\Models\AnonymousIdentity;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\ComplaintStep;
use App\Models\SchoolStaff;
use App\Models\User;
use App\Notifications\ComplaintStatusChanged;
use App\Services\ComplaintRouteService;
use App\Services\IdentityResolutionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    public Complaint $complaint;
    public string $responseMessage = '';
    public string $confirmChoice = '';
    public string $officerNote = '';
    public string $reviewNote = '';
    public string $flash = '';
    public string $identityReason = '';
    public ?string $revealedName = null;
    public ?string $revealedEmail = null;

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
        Gate::authorize('review', $this->complaint);
        // Only where a child may be in danger: for anything else, no authority needs the name.
        abort_unless($this->complaint->is_child_safety_flag, 403, 'The name behind this complaint is protected.');

        $this->validate(['identityReason' => ['required', 'string', 'min:10', 'max:500']], [
            'identityReason.required' => 'You must state a reason before identity can be revealed.',
            'identityReason.min' => 'Please provide a more specific reason (at least 10 characters).',
        ]);

        $user = app(IdentityResolutionService::class)->resolve(
            $this->complaint->anonymous_ref,
            'complaint-identity-reveal',
            $this->identityReason
        );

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

        // The submitter, not a member of staff — so no user_id and no IP go
        // into the trail (AuditLog::recordAnonymous). Logging who confirmed
        // which complaint would undo the anonymisation the complaint itself
        // is built around.
        AuditLog::recordAnonymous('complaint.resolution_confirmed', $this->complaint, [
            'anonymous_ref' => $this->complaint->anonymous_ref,
            'confirmation' => $this->confirmChoice,
            'new_status' => $newStatus,
        ]);

        app(ComplaintRouteService::class)->answered($this->complaint->refresh(), $this->confirmChoice);
        $this->complaint->refresh()->load(['resolution', 'statusHistory']);

        if ($this->complaint->hidden_from_school) {
            return;
        }

        $this->notifySchoolStaff('Complaint '.$this->complaint->complaint_number.' was marked "'.$newStatus.'" by the submitter.');
    }

    /** The authority that has the complaint says what it is doing, or has done. */
    public function officerAct(string $kind, ComplaintRouteService $route): void
    {
        $this->validate(['officerNote' => ['required', 'string', 'min:10', 'max:3000']], [], ['officerNote' => 'note']);
        $route->act(Auth::user(), $this->complaint, $kind, trim($this->officerNote));
        $this->reset('officerNote');
        $this->complaint->refresh()->load(['resolution', 'statusHistory']);
        $this->flash = 'Saved. The person who complained and the vigilance officer are told.';
    }

    public function vigilanceReview(bool $enough, ComplaintRouteService $route): void
    {
        $this->validate(['reviewNote' => ['required', 'string', 'min:10', 'max:3000']], [], ['reviewNote' => 'note']);
        $route->review(Auth::user(), $this->complaint, $enough, trim($this->reviewNote));
        $this->reset('reviewNote');
        $this->complaint->refresh()->load(['resolution', 'statusHistory']);
        $this->flash = 'Review saved.';
    }

    public function with(ComplaintRouteService $route): array
    {
        Gate::authorize('view', $this->complaint);
        $owner = $this->complaint->isSubmitter(Auth::id());
        $officer = ComplaintRouteService::levelsOf(Auth::user()) !== [] && ! $owner;

        return [
            'steps' => $this->complaint->steps()->get(),
            // The school learns where the complaint is, not what the authorities write.
            'seesNotes' => $owner || $officer || Auth::user()->hasRole('system_admin'),
            // What a vigilance officer thinks of a colleague's action is for the authorities.
            'seesReviews' => $officer || Auth::user()->hasRole('system_admin'),
            'mayAct' => ! $owner && $route->mayAct(Auth::user(), $this->complaint),
            'mayReview' => $officer && Auth::user()->hasRole('vigilance_officer') && ! in_array($this->complaint->status, ComplaintRouteService::FINISHED, true),
            'owner' => $owner,
            // The reference is the same on all of a person's complaints and ratings, so an authority is not shown it.
            'officer' => $officer,
            'canRespond' => Gate::allows('respond', $this->complaint),
            'canConfirm' => Gate::allows('confirmResolution', $this->complaint)
                && in_array($this->complaint->status, ['action_taken', 'school_responded'], true),
            'canRevealIdentity' => $this->complaint->is_child_safety_flag && Gate::allows('review', $this->complaint) && Auth::user()->can('access-protected-identity'),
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
            <p class="text-xs text-gray-400 mt-4">Submitted {{ $officer ? 'by a verified '.$complaint->submitted_role : 'as '.$complaint->anonymous_ref.' ('.$complaint->submitted_role.')' }} &middot; Severity: {{ $complaint->severity }}</p>

            @if ($complaint->evidence->isNotEmpty())
                <div class="mt-4">
                    <h4 class="text-sm font-medium text-gray-700">Evidence</h4>
                    @foreach ($complaint->evidence as $evidence)
                        <a href="{{ route('complaints.evidence.download', [$complaint, $evidence]) }}" class="text-sm text-indigo-600 hover:underline block">{{ $owner ? $evidence->original_filename : 'File '.$loop->iteration.' ('.Str::afterLast($evidence->mime_type, '/').')' }}</a>
                    @endforeach
                </div>
            @endif
        </div>

        @if ($flash) <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div> @endif

        <div class="bg-white rounded-lg shadow p-6">
            <h3 class="font-semibold text-gray-900 mb-3">Four levels of authority</h3>
            <ol class="grid sm:grid-cols-2 gap-3 text-sm">
                @foreach (ComplaintRouteService::LEVELS as $n => $name)
                    @php $now = $complaint->level === $n; $been = $steps->where('level', $n)->whereNotIn('kind', ['review'])->isNotEmpty(); @endphp
                    <li class="rounded border p-3 {{ $now ? 'border-indigo-600 bg-indigo-50' : 'border-gray-200' }}" @if ($now) aria-current="step" @endif>
                        <span class="font-medium text-gray-900">{{ $n }}. {{ $name }}</span>
                        <span class="block text-gray-600">{{ $now ? (in_array($complaint->status, ComplaintRouteService::FINISHED, true) ? 'Finished here' : ($complaint->level_due_at ? 'Must act by '.$complaint->level_due_at->copy()->timezone('Asia/Kolkata')->format('j M, g:i a') : 'Has acted')) : ($been ? 'Done' : ($n === 4 ? 'Gets a copy of every step' : ($n < $complaint->level ? 'No officer appointed' : 'Next, if this is not solved'))) }}</span>
                    </li>
                @endforeach
            </ol>
            @if ($steps->isNotEmpty())
                <ol class="mt-4 space-y-3 text-sm">
                    @foreach ($steps as $step)
                        @continue($step->kind === 'review' && ! $seesReviews)
                        <li wire:key="step-{{ $step->id }}" class="border-l-2 border-gray-200 pl-3">
                            <p class="text-gray-900">{{ ComplaintStep::KINDS[$step->kind] ?? $step->kind }}{{ in_array($step->kind, ['sent', 'action', 'escalated', 'review'], true) ? ' the '.lcfirst(ComplaintRouteService::LEVELS[$step->level]) : '' }}</p>
                            @if ($step->note && $seesNotes) <p class="text-gray-700 whitespace-pre-line">{{ $step->note }}</p> @endif
                            <p class="text-xs text-gray-600">{{ $step->created_at->copy()->timezone('Asia/Kolkata')->format('j M Y, g:i a') }}</p>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>

        @if ($mayAct)
            <form wire:submit="officerAct('action')" class="bg-white rounded-lg shadow p-6 space-y-3">
                <h3 class="font-semibold text-gray-900">Record what you have done</h3>
                <label for="officerNote" class="block text-sm text-gray-700">The person who complained and the vigilance officer read this. The school does not.</label>
                <textarea wire:model="officerNote" id="officerNote" rows="4" maxlength="3000" class="w-full rounded border-gray-300 text-sm"></textarea>
                <x-input-error :messages="$errors->get('officerNote')" />
                <div class="flex flex-wrap gap-3">
                    <x-erp-button>I have taken action</x-erp-button>
                    <x-erp-button type="button" quiet wire:click="officerAct('investigating')">I am looking into it</x-erp-button>
                </div>
                <p class="text-xs text-gray-600">Looking into it does not stop the time limit. Only action does.</p>
            </form>
        @endif

        @if ($mayReview)
            <form wire:submit="vigilanceReview(true)" class="bg-white rounded-lg shadow p-6 space-y-3">
                <h3 class="font-semibold text-gray-900">Vigilance review</h3>
                <label for="reviewNote" class="block text-sm text-gray-700">Is what the authority did enough? Only the authorities read this.</label>
                <textarea wire:model="reviewNote" id="reviewNote" rows="3" maxlength="3000" class="w-full rounded border-gray-300 text-sm"></textarea>
                <x-input-error :messages="$errors->get('reviewNote')" />
                <div class="flex flex-wrap gap-3">
                    <x-erp-button>It is enough</x-erp-button>
                    <x-erp-button type="button" quiet wire:click="vigilanceReview(false)" wire:confirm="Move this complaint up to the next authority?">Not enough, move it up</x-erp-button>
                </div>
            </form>
        @endif

        <div class="bg-white rounded-lg shadow p-6">
            <h3 class="font-semibold text-gray-900 mb-3">Responses</h3>
            @forelse ($complaint->responses as $response)
                <div class="border-b last:border-0 py-3">
                    <p class="text-xs text-gray-400 uppercase">{{ $response->responder_type }} &middot; {{ $response->created_at->diffForHumans() }}</p>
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
                    Exceptional access only. A reason is required and every reveal is permanently logged with your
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
