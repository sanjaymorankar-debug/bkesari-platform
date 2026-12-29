{{-- Std 8 to 12: the day first, then results and exams. --}}
@php $first = $closed ? null : $lessons->first(); @endphp
<header class="look-hello">
    <div>
        <p>{{ $date->translatedFormat('l j F') }}</p>
        <h1>{{ __('Today, :name', ['name' => $firstName]) }}</h1>
    </div>
</header>

<div class="look-stack">
    <section class="night" aria-labelledby="night-title">
        <svg viewBox="0 0 358 224" preserveAspectRatio="xMaxYMin slice" aria-hidden="true"><g fill="none" stroke="#3D37A8" stroke-width="22"><circle cx="320" cy="30" r="40"/><circle cx="320" cy="30" r="84"/><circle cx="320" cy="30" r="128"/></g><circle cx="320" cy="30" r="16" fill="#FF8A75"/></svg>
        @if ($first)
            <p class="night__chip">{{ trans_choice(':count lesson today|:count lessons today', $lessons->count()) }}</p>
            <div>
                <p>{{ __('Period :n', ['n' => $first->period]) }}</p>
                <h2 id="night-title">{{ $first->teaching->subject->name }}</h2>
                <p>{{ collect([$first->room, $first->teaching->teacher->name])->filter()->join(', ') }}</p>
            </div>
        @else
            <p class="night__chip">{{ __('Today') }}</p>
            <div>
                <h2 id="night-title">{{ $closed ? __('No school today') : __('No lessons to show today') }}</h2>
                @unless ($closed) <p>{{ __('Your school puts your timetable here when it is ready.') }}</p> @endunless
            </div>
        @endif
    </section>

    @if ($first && $lessons->count() > 1)
        <ol class="look-lessons">
            @foreach ($lessons->skip(1) as $lesson)
                <li><span>{{ __('Period :n', ['n' => $lesson->period]) }}</span><strong>{{ $lesson->teaching->subject->name }}</strong><span>{{ $lesson->room }}</span></li>
            @endforeach
        </ol>
    @endif

    @if ($card)
        <a href="{{ route('school-erp.report-card', $card) }}" wire:navigate class="look-go look-go--hot"><x-edu-icon name="atip" /><span><strong>{{ __(':exam results are out', ['exam' => $card->exam->name]) }}</strong>{{ __('See your report card') }}</span><x-edu-icon name="arrow-right" /></a>
    @endif
    @foreach ($papers as $paper)
        <a href="{{ route('competitive-exams.index') }}" wire:navigate class="look-go"><x-edu-icon name="pencil" /><span><strong>{{ $paper->title }}</strong>{{ $paper->isShort() ? __('A short paper on what you learned') : __('A practice paper, when you are ready') }}</span><x-edu-icon name="arrow-right" /></a>
    @endforeach
</div>
