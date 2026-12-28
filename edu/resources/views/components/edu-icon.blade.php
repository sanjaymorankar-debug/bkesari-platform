@props(['name'])

{{-- An icon by name: the Kesari sprite, plus the few this app's age looks
     need and the shared set does not have. Same grid and stroke. The hand is
     from Lucide (ISC licence). --}}
@php
    $own = [
        'hand' => '<path d="M18 11V6a2 2 0 0 0-4 0M14 10V4a2 2 0 0 0-4 0v2M10 10.5V6a2 2 0 0 0-4 0v8M18 8a2 2 0 1 1 4 0v6a8 8 0 0 1-8 8h-2c-2.8 0-4.5-.86-5.99-2.34l-3.6-3.6a2 2 0 0 1 2.83-2.82L7 15"/>',
        'star' => '<path d="m12 3.5 2.6 5.4 5.9.8-4.3 4.1 1 5.9L12 16.9l-5.2 2.8 1-5.9-4.3-4.1 5.9-.8z"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'speak' => '<path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5z"/><path d="M15.5 9a4.2 4.2 0 0 1 0 6M18 6.5a8 8 0 0 1 0 11"/>',
        'pencil' => '<path d="m4 20 1-4.5L16 4.5 19.5 8 8.5 19z"/><path d="m14 6.5 3.5 3.5"/>',
        'abc' => '<path d="m3.5 17 4-10 4 10M5 13.5h5"/><path d="M14.5 7v10M14.5 12.5a2.75 2.75 0 1 1 0 3.5"/>',
        'count' => '<path d="M5 8.5 7.5 7v10M12 9a2.5 2.5 0 1 1 4.3 1.7L12 17h5"/>',
        'ball' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 3.5c3 5 3 12 0 17M3.5 12c5-3 12-3 17 0"/>',
        'music' => '<circle cx="7" cy="17.5" r="2.5"/><circle cx="17" cy="15.5" r="2.5"/><path d="M9.5 17.5V6l10-2v11.5"/>',
        'beaker' => '<path d="M9 3.5h6M10 3.5V10l-5 8.5a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2L14 10V3.5M7.5 15h9"/>',
    ];
@endphp
@if (isset($own[$name]))
    <svg {{ $attributes->merge(['class' => 'k-icon']) }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">{!! $own[$name] !!}</svg>
@else
    <x-k-icon :name="$name" {{ $attributes }} />
@endif
