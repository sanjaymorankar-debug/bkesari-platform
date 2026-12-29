<?php

use App\Models\School;
use App\Support\Look;
use App\Support\Menu;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** Behind "I need help": who to call, and how to tell somebody, in few words. */
new #[Layout('layouts.app')] class extends Component
{
    public function with(): array
    {
        $school = Menu::schoolFor(Auth::user(), 'student');

        return ['look' => Look::forStudent(Auth::user()), 'school' => $school ? School::find($school) : null, 'own' => ! Auth::user()->isSchoolMade()];
    }

    public function rendering($view): void
    {
        $view->title(__('Get help'));
    }
}; ?>

<div class="look-home" data-look="{{ $look }}">
    <header class="look-hello"><div>
        <h1>{{ __('We can help') }}</h1>
        <p>{{ __('You have done nothing wrong by asking.') }}</p>
    </div></header>
    <div class="look-stack">
        <a href="tel:1098" class="look-go look-go--help"><x-edu-icon name="phone" /><span><strong>{{ __('Call 1098') }}</strong>{{ __('Childline. Free, day and night.') }}</span><x-edu-icon name="arrow-right" /></a>
        <a href="tel:112" class="look-go look-go--help"><x-edu-icon name="shield" /><span><strong>{{ __('Call 112') }}</strong>{{ __('Police or ambulance, if there is danger now.') }}</span><x-edu-icon name="arrow-right" /></a>
        @if ($school)
            <a href="{{ route('safeguarding.report', $school) }}" wire:navigate class="look-go"><x-edu-icon name="hand" /><span><strong>{{ __('Someone hurt me or scares me') }}</strong>{{ __('Write it here. Only the child safety team reads it.') }}</span><x-edu-icon name="arrow-right" /></a>
        @endif
        @if ($own)
            <a href="{{ route('complaints.create') }}" wire:navigate class="look-go"><x-edu-icon name="flag" /><span><strong>{{ __('Something is wrong at school') }}</strong>{{ __('Broken things, teaching, bullying. The school does not see your name.') }}</span><x-edu-icon name="arrow-right" /></a>
        @endif
        <p class="look-note">{{ __('You can also tell a grown-up you trust, at home or at school.') }}</p>
    </div>
</div>
