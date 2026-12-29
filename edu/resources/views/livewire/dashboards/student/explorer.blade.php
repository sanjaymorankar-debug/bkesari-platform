{{-- Std 4 to 7. The day's lessons are stops on a road, however many there are. --}}
@php
    $row = 118;
    $rows = max(1, (int) ceil($lessons->count() / 3));
    $height = $rows * $row + 34;
    $stops = $lessons->values()->map(function ($lesson, int $i) use ($row): array {
        $line = intdiv($i, 3);
        $place = $i % 3;

        return ['lesson' => $lesson, 'x' => [60, 180, 300][$line % 2 === 0 ? $place : 2 - $place], 'y' => 50 + $line * $row + ($place === 1 ? 14 : 0)];
    });
    $road = '';
    foreach ($stops as $i => $stop) {
        if ($i === 0) {
            $road = "M{$stop['x']} {$stop['y']}";

            continue;
        }
        $from = $stops[$i - 1];
        // A turn at the end of a line swings out past the last stop.
        $out = $from['x'] === $stop['x'] ? ($stop['x'] > 180 ? 52 : -52) : 0;
        $road .= $out !== 0
            ? ' C'.($from['x'] + $out)." {$from['y']} ".($stop['x'] + $out)." {$stop['y']} {$stop['x']} {$stop['y']}"
            : ' C'.(($from['x'] + $stop['x']) / 2)." {$from['y']} ".(($from['x'] + $stop['x']) / 2)." {$stop['y']} {$stop['x']} {$stop['y']}";
    }
@endphp
<header class="look-hello">
    <div>
        <h1>{{ __('Hi :name', ['name' => $firstName]) }}</h1>
        <p>@if ($schoolClass){{ __('Class :grade', ['grade' => $schoolClass->label()]) }}, @endif{{ $date->translatedFormat('l j F') }}</p>
    </div>
</header>

<div class="look-stack">
    @if ($closed || $lessons->isEmpty())
        <section class="look-card look-card--free">
            <x-edu-icon :name="$closed ? 'sun' : 'calendar'" />
            <h2>{{ $closed ? __('No school today') : __('No lessons to show today') }}</h2>
            <p>{{ $closed ? __('Enjoy your day.') : __('Your school puts your timetable here when it is ready.') }}</p>
        </section>
    @else
        <section class="map" style="--map-h: {{ $height }}px" aria-label="{{ __('Today’s lessons') }}">
            <svg viewBox="0 0 360 {{ $height }}" preserveAspectRatio="none" aria-hidden="true">
                <rect width="360" height="{{ $height }}" fill="#B9E3A4"/>
                @for ($i = 0; $i < $rows - 1; $i += 2)
                    <path d="M-5 {{ $i * $row + 104 }}c60 18 90-16 150 0s70 26 120 8 60-22 100-8v22c-40-14-50-10-100 8s-60 6-120-8-90 18-150 0z" fill="#7CC7EE"/>
                @endfor
                <path d="{{ $road }}" fill="none" stroke="#FBE7BC" stroke-width="28" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                <path d="{{ $road }}" fill="none" stroke="#A87A2E" stroke-width="3" stroke-dasharray="2 11" stroke-linecap="round" vector-effect="non-scaling-stroke"/>
            </svg>
            <ol>
                @foreach ($stops as $i => $stop)
                    <li style="--x: {{ round($stop['x'] / 3.6, 2) }}%; --y: {{ $stop['y'] }}px">
                        <span class="map__stop {{ $i === 0 ? 'map__stop--first' : '' }}"><x-edu-icon :name="\App\Support\SubjectIcon::for($stop['lesson']->teaching->subject->name)" /></span>
                        <span class="map__name"><span class="k-sr-only">{{ __('Period :n', ['n' => $stop['lesson']->period]) }}: </span>{{ $stop['lesson']->teaching->subject->name }}</span>
                    </li>
                @endforeach
            </ol>
        </section>
    @endif

    @foreach ($papers as $paper)
        <a href="{{ route('competitive-exams.index') }}" wire:navigate class="look-go">
            <x-edu-icon name="pencil" /><span><strong>{{ $paper->title }}</strong>{{ $paper->isShort() ? __('A short paper on what you learned') : __('A practice paper, when you are ready') }}</span><x-edu-icon name="arrow-right" />
        </a>
    @endforeach
    @if ($card)
        <a href="{{ route('school-erp.report-card', $card) }}" wire:navigate class="look-go look-go--hot"><x-edu-icon name="atip" /><span><strong>{{ $card->exam->name }}</strong>{{ __('See your report card') }}</span><x-edu-icon name="arrow-right" /></a>
    @endif
</div>
