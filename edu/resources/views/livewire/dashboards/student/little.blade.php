{{-- Std 1 to 3 and younger. The pictures are the menu; few words; read aloud. --}}
@php
    // Whole class names, here and elsewhere: the CSS build keeps only the ones it can read.
    $tiles = array_filter([
        $schoolClass ? ['sun', __('My day'), route('school-erp.timetable', $school), 'little-tile--sun'] : null,
        $school ? ['bell', __('News'), route('school-erp.notices', $school), 'little-tile--sky'] : null,
        $own ? ['sprout', __('I am growing'), route('growth.show', Auth::id()), 'little-tile--leaf'] : null,
        $own ? ['heart', __('Things I like'), route('career.show', Auth::id()), 'little-tile--rose'] : null,
        ! $own && $schoolRecords !== [] ? ['atip', __('My school record'), route('school-erp.student', [$schoolRecords[0], Auth::id()]), 'little-tile--leaf'] : null,
    ]);
@endphp
<header class="little-scene">
    <svg viewBox="0 0 390 300" preserveAspectRatio="xMidYMax slice" aria-hidden="true">
        <g fill="#FFC530" transform="translate(42 47) scale(.8)"><circle cx="322" cy="96" r="32"/><path d="M322 46v-14M322 160v-14M272 96h-14M386 96h-14M287 61l-10-10M357 131l10 10M287 131l-10 10M357 61l10-10" stroke="#FFC530" stroke-width="6" stroke-linecap="round"/></g>
        <g fill="#FFFFFF"><circle cx="40" cy="128" r="16"/><circle cx="62" cy="118" r="21"/><circle cx="86" cy="130" r="15"/><rect x="26" y="128" width="74" height="17" rx="8"/></g>
        <path d="M-200 200c260-50 320-46 390-14s200 20 400-18v140h-790z" fill="#9AD67F"/><path d="M-200 246c270-36 350-30 420-8s170 12 370-10v80h-790z" fill="#5FB565"/>
        <path d="M208 226c-6 24 24 30 8 80" stroke="#F6D9A0" stroke-width="26" fill="none"/>
        <rect x="150" y="146" width="116" height="80" fill="#FFF3D6"/><path d="M138 148l70-44 70 44z" fill="#D9532F"/><rect x="196" y="186" width="24" height="40" rx="12" fill="#1F6FB8"/><rect x="162" y="164" width="20" height="20" rx="4" fill="#BDE5FF"/><rect x="234" y="164" width="20" height="20" rx="4" fill="#BDE5FF"/><circle cx="208" cy="132" r="9" fill="#FFC530"/><path d="M208 104V70" stroke="#2E1F14" stroke-width="3" stroke-linecap="round"/><path d="M209 71h30l-8 9 8 9h-30z" fill="#F07B22"/>
        <rect x="62" y="184" width="12" height="48" rx="5" fill="#8A5A33"/><g fill="#2A7A46"><circle cx="68" cy="166" r="34"/><circle cx="44" cy="182" r="20"/><circle cx="92" cy="182" r="20"/></g><g fill="#FFC530"><ellipse cx="54" cy="172" rx="6" ry="8"/><ellipse cx="80" cy="160" rx="6" ry="8"/><ellipse cx="86" cy="186" rx="6" ry="8"/></g>
        <rect x="322" y="194" width="10" height="36" rx="5" fill="#8A5A33"/><circle cx="327" cy="178" r="24" fill="#2A7A46"/>
    </svg>
    <div class="little-scene__words">
        <h1 data-say>{{ __('Hello, :name', ['name' => $firstName]) }}</h1>
        <p data-say>{{ __('It is :day', ['day' => $date->translatedFormat('l')]) }}</p>
    </div>
    {{-- The browser's own voice, and no button where it has none. --}}
    <button type="button" class="little-say" x-data x-cloak x-show="'speechSynthesis' in window" aria-label="{{ __('Read to me') }}"
        x-on:click="const u = new SpeechSynthesisUtterance([...document.querySelectorAll('[data-say]')].map(e => e.textContent.trim()).join('. ')); u.lang = { mr: 'mr-IN', hi: 'hi-IN' }[document.documentElement.dataset.locale] ?? 'en-IN'; u.rate = 0.85; speechSynthesis.cancel(); speechSynthesis.speak(u)"><x-edu-icon name="speak" /></button>
</header>

<nav class="little-tiles" aria-label="{{ __('Where do you want to go?') }}">
    @foreach ($tiles as [$icon, $label, $href, $colour])
        <a href="{{ $href }}" wire:navigate class="little-tile {{ $colour }}"><x-edu-icon :name="$icon" /><span data-say>{{ $label }}</span></a>
    @endforeach
    <a href="{{ route('help') }}" wire:navigate class="little-tile little-tile--help"><x-edu-icon name="hand" /><span data-say>{{ __('I need help') }}</span></a>
</nav>

@if ($lessons->isNotEmpty() && ! $closed)
    <section class="look-stack" aria-labelledby="little-day">
        <h2 id="little-day">{{ __('Today at school') }}</h2>
        <ol class="little-day">
            @foreach ($lessons as $lesson)
                <li><x-edu-icon :name="\App\Support\SubjectIcon::for($lesson->teaching->subject->name)" /><span>{{ $lesson->teaching->subject->name }}</span></li>
            @endforeach
        </ol>
    </section>
@elseif ($closed)
    <p class="look-stack little-free">{{ __('No school today') }}</p>
@endif
