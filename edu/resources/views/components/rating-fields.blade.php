@props(['components', 'questions' => [], 'scale', 'boxes', 'feelingLabel', 'commentLabel', 'scores' => []])
{{-- The questions of a teacher's or a school's rating (App\Livewire\Concerns\CollectsRating). --}}
<fieldset>
    <legend class="font-semibold text-gray-900">{{ $feelingLabel }}</legend>
    <div class="flex flex-wrap gap-3 mt-3">
        @foreach (App\Support\RatingForm::FEELINGS as $key => $label)
            <label class="flex items-center gap-2 px-4 py-2 rounded border border-gray-300 text-sm text-gray-900"><input type="radio" name="feeling" wire:model="feeling" value="{{ $key }}"> {{ $label }}</label>
        @endforeach
    </div>
</fieldset>

<div class="space-y-5">
    <p class="text-sm text-gray-600">Leave out any question you are not sure about.</p>
    @foreach ($components as $c)
        <fieldset wire:key="component-{{ $c->key }}">
            <legend class="text-sm font-medium text-gray-900">{{ $questions[$c->key] ?? $c->label }}</legend>
            <div class="flex flex-wrap gap-x-5 gap-y-2 mt-2">
                @foreach ($scale as $n => $label)
                    <label class="flex items-center gap-2 text-sm text-gray-700 py-1"><input type="radio" name="score-{{ $c->key }}" wire:model="scores.{{ $c->key }}" value="{{ $n }}"> {{ $label }}</label>
                @endforeach
            </div>
        </fieldset>
    @endforeach
    <x-input-error :messages="$errors->get('scores')" />
</div>

<fieldset>
    <legend class="font-semibold text-gray-900">Tick all that are true</legend>
    <div class="grid sm:grid-cols-2 gap-x-6 gap-y-2 mt-3">
        @foreach ($boxes as $key => $label)
            <label class="flex items-start gap-2 text-sm text-gray-700 py-1"><input type="checkbox" wire:model="ticked" value="{{ $key }}" class="mt-1 rounded border-gray-300"> <span>{{ $label }}</span></label>
        @endforeach
    </div>
</fieldset>

<div>
    <label for="overallComment" class="block font-semibold text-gray-900">{{ $commentLabel }}</label>
    <p id="comment-hint" class="text-sm text-gray-600">Good or bad, in your own words. Do not write your name.</p>
    <textarea wire:model="overallComment" id="overallComment" rows="4" maxlength="2000" aria-describedby="comment-hint" class="border-gray-300 rounded-md shadow-sm mt-2 w-full"></textarea>
    <x-input-error :messages="$errors->get('overallComment')" />
</div>
