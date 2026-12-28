{!! $student->name !!}
Papers on the chapters taught at school.

@foreach ($attempts as $a)
{!! $a->exam->topic?->name ?? $a->exam->title !!} ({!! $a->exam->topic?->subject !!}): {{ (float) $a->marks_awarded }} of {{ (float) $a->marks_available }} ({{ $a->percentage() }}%)
@endforeach

See the answers and every earlier report (you need to sign in):
{!! $url !!}

You get this because you are {!! $student->name !!}'s verified guardian on Education.
