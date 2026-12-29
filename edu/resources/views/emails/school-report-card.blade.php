<!DOCTYPE html>
<html lang="en">
<body style="font-family: sans-serif; color: #1f2937; max-width: 560px; margin: 0 auto; padding: 24px;">
    <h2 style="margin-bottom: 4px;">{{ $body['student'] }}</h2>
    <p style="margin-top: 0;">{{ $body['exam'] }}, {{ $body['year'] }}. {{ $body['school'] }}, class {{ $body['class'] }}, roll number {{ $body['roll_no'] }}.</p>
    @if ($body['corrected']) <p><strong>{{ $body['corrected'] }}.</strong> This replaces the report card sent before.</p> @endif
    <table style="width: 100%; border-collapse: collapse;" cellpadding="8">
        <tr style="text-align: left; border-bottom: 1px solid #9ca3af;"><th scope="col">Subject</th><th scope="col" style="text-align: right;">Total</th><th scope="col">Grade</th></tr>
        @foreach ($body['lines'] as $line)
            <tr style="border-bottom: 1px solid #e5e7eb;"><td>{{ $line['subject'] }}</td><td style="text-align: right;">{{ $line['total'] }} of 100</td><td>{{ $line['grade'] }}@unless ($line['passed']) (needs support)@endunless</td></tr>
        @endforeach
    </table>
    @if ($body['attendance']['percent'] !== null) <p>Attendance: {{ $body['attendance']['attended'] }} of {{ $body['attendance']['total'] }} days.</p> @endif
    @if ($body['remark']) <p><strong>Class teacher’s remarks:</strong> {{ $body['remark'] }}</p> @endif
    <p style="margin-top: 24px;"><a href="{{ $url }}">Open the full report card</a> (you need to sign in)</p>
    <p style="color: #6b7280; font-size: 13px;">You get this because you are {{ $body['student'] }}'s verified guardian on Education. Grades are not ranks.</p>
</body>
</html>
