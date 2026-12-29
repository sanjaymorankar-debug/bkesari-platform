@if (Auth::user()->isSchoolMade())
    <section class="k-card edu-panel" aria-labelledby="own-title">
        <h2 id="own-title" class="edu-panel__title">{{ __('Make this account your own') }}</h2>
        <p>{{ __('Your school made this sign-in. Add your own email to open complaints, ratings and your private records.') }}</p>
        <a href="{{ route('account.own') }}" wire:navigate class="k-btn k-btn--soft">{{ __('Add my email') }}</a>
    </section>
@endif
@if ($notices->isNotEmpty())
    <section class="k-card edu-panel" aria-labelledby="notices-title">
        <h2 id="notices-title" class="edu-panel__title">{{ __('New notices') }}</h2>
        <ul class="edu-rows" role="list">
            @foreach ($notices as $notice)
                <li><div class="edu-rows__main">
                    <a href="{{ route('school-erp.notices', ['school' => $notice->school_id, 'notice' => $notice->id]) }}" wire:navigate class="edu-rows__title k-link">{{ $notice->title }}</a>
                    <p class="edu-rows__sub">{{ $notice->school->name }}, {{ $notice->show_from->format('j M Y') }}</p>
                </div></li>
            @endforeach
        </ul>
    </section>
@endif
