{!! $attempt->student->name !!}
{!! $attempt->exam->title !!}, Std {{ $attempt->exam->standard }}. Submitted {{ $attempt->submitted_at->timezone('Asia/Kolkata')->format('j M Y') }}.

{{ (float) $attempt->marks_awarded }} of {{ (float) $attempt->marks_available }} marks ({{ $attempt->percentage() }}%)
{{ $attempt->correct_count }} correct, {{ $attempt->partly_correct_count }} partly correct, {{ $attempt->incorrect_count }} incorrect, {{ $attempt->unanswered_count }} not answered.
@if ($attempt->level_reached)
Level reached: {{ App\Models\ExamQuestion::LEVELS[$attempt->level_reached] }}. The questions got harder or easier with the answers.
@endif

@foreach ($subjects as $subject => $score)
{!! $subject !!}: {{ $score['marks'] }} of {{ $score['full'] }} ({{ $score['percent'] }}%)
@if ($score['topics']->count() > 1)
@foreach ($score['topics'] as $topic => $part)
  - {!! $topic !!}: {{ $part['marks'] }} of {{ $part['full'] }} ({{ $part['percent'] }}%)
@endforeach
@endif

@endforeach
See every question and answer (you need to sign in):
{!! $url !!}

You get this because you are {!! $attempt->student->name !!}'s verified guardian on Education.
