@props(['components', 'choices', 'comment'])
{{-- Every point is chosen, none is filled in beforehand, and any can be left out. --}}
<p class="text-sm text-gray-600">Choose for each one, or leave it out if you do not know.</p>
<x-input-error :messages="$errors->get('scores')" />
@foreach ($components as $c)
    <fieldset wire:key="score-{{ $c->key }}" class="border-b pb-4">
        <legend class="text-sm font-medium text-gray-900 mb-2">{{ $c->label }}</legend>
        <div class="flex flex-wrap gap-x-5 gap-y-2">
            @foreach (\App\Support\FeedbackChoices::SCALE as $n => $word)
                <label class="flex items-center gap-2 text-sm text-gray-700"><input type="radio" wire:model="scores.{{ $c->key }}" name="score-{{ $c->key }}" value="{{ $n }}" class="text-indigo-600"> {{ $word }}</label>
            @endforeach
        </div>
    </fieldset>
@endforeach
<fieldset>
    <legend class="text-sm font-medium text-gray-900 mb-2">Tick what is true for you</legend>
    <div class="grid sm:grid-cols-2 gap-2">
        @foreach ($choices as $key => $text)
            <label wire:key="tick-{{ $key }}" class="flex items-start gap-2 text-sm text-gray-700"><input type="checkbox" wire:model="ticked" value="{{ $key }}" class="mt-0.5 rounded border-gray-300 text-indigo-600"> {{ $text }}</label>
        @endforeach
    </div>
</fieldset>
<div>
    <label for="overallComment" class="block text-sm font-medium text-gray-900 mb-1">{{ $comment }}</label>
    <textarea wire:model="overallComment" id="overallComment" rows="4" maxlength="2000" class="w-full rounded border-gray-300 text-sm"></textarea>
    <p class="text-xs text-gray-600 mt-1">Good or bad, in your own words. Leave out your name and your child’s name.</p>
    <x-input-error :messages="$errors->get('overallComment')" class="mt-2" />
</div>
<div class="rounded border border-red-200 bg-red-50 p-4 text-sm text-red-900">If someone hurts a child, touches them, or makes them afraid, do not only write it here. {{ $slot }} Childline is 1098, free, day and night.</div>
