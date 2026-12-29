{!! $body['student'] !!}
{!! $body['exam'] !!}, {!! $body['year'] !!}. {!! $body['school'] !!}, class {!! $body['class'] !!}, roll number {!! $body['roll_no'] !!}.
@if ($body['corrected'])

{!! $body['corrected'] !!}. This replaces the report card sent before.
@endif

@foreach ($body['lines'] as $line)
{!! $line['subject'] !!}: {{ $line['total'] }} of 100, grade {{ $line['grade'] }}@if (! $line['passed']) (needs support)@endif

@endforeach

@if ($body['attendance']['percent'] !== null)
Attendance: {{ $body['attendance']['attended'] }} of {{ $body['attendance']['total'] }} days.
@endif
@if ($body['remark'])
Class teacher’s remarks: {!! $body['remark'] !!}
@endif

Open the full report card (you need to sign in):
{!! $url !!}

You get this because you are {!! $body['student'] !!}'s verified guardian on Education. Grades are not ranks.
