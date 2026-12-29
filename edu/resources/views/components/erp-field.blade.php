@props(['label', 'name', 'type' => 'text'])
{{-- One labelled input bound to a Livewire property, with its error under it. --}}
<div>
    <label for="{{ $name }}" class="block text-sm font-medium text-gray-700 mb-1">{{ $label }}</label>
    @if ($type === 'select')
        <select wire:model="{{ $name }}" id="{{ $name }}" {{ $attributes->merge(['class' => 'w-full rounded border-gray-300 text-sm']) }}>{{ $slot }}</select>
    @else
        <input type="{{ $type }}" wire:model="{{ $name }}" id="{{ $name }}" {{ $attributes->merge(['class' => 'w-full rounded border-gray-300 text-sm']) }}>
    @endif
    <x-input-error :messages="$errors->get($name)" class="mt-2" />
</div>
