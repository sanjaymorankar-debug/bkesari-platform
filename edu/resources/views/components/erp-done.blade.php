@props(['message'])
@if ($message)
    <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $message }}</div>
@endif
