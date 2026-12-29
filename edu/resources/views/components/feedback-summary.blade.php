@props(['summary', 'labels', 'comments' => false])
@if (! $summary['enough'])
    <p class="text-sm text-gray-600">{{ $summary['people'] === 0 ? 'Nobody has rated yet.' : 'Not enough ratings yet.' }} A summary shows once {{ \App\Services\FeedbackSummaryService::ENOUGH }} people have rated, so that nobody can be guessed.</p>
@else
    <p class="text-sm text-gray-600 mb-4">{{ $summary['people'] }} people have rated.</p>
    <dl class="grid sm:grid-cols-2 gap-x-8 gap-y-2 text-sm">
        @foreach ($summary['scores'] as $key => $score) <div class="flex justify-between gap-4 border-b py-1"><dt class="text-gray-700">{{ $labels[$key] ?? $key }}</dt><dd class="tabular-nums font-medium text-gray-900">{{ $score }} of 5</dd></div> @endforeach
    </dl>
    @if ($summary['ticked']->isNotEmpty())
        <h4 class="font-medium text-gray-900 mt-4 mb-1 text-sm">What several people ticked</h4>
        <ul class="text-sm text-gray-700 space-y-1">@foreach ($summary['ticked'] as $text => $n) <li class="flex justify-between gap-4"><span>{{ $text }}</span><span class="tabular-nums">{{ $n }} people</span></li> @endforeach</ul>
    @endif
    @if ($comments && $summary['comments']->isNotEmpty())
        <h4 class="font-medium text-gray-900 mt-4 mb-1 text-sm">What people wrote</h4>
        <ul class="space-y-2 text-sm text-gray-700">@foreach ($summary['comments'] as $c) <li class="border-l-2 border-gray-200 pl-3 whitespace-pre-line">{{ $c }}</li> @endforeach</ul>
    @endif
@endif
