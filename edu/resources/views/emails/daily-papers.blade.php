<!DOCTYPE html>
<html lang="en">
<body style="font-family: sans-serif; color: #1f2937; max-width: 560px; margin: 0 auto; padding: 24px;">
    <h2 style="margin-bottom: 4px;">{{ $student->name }}</h2>
    <p style="margin-top: 0;">Papers on the chapters taught at school.</p>
    <table style="width: 100%; border-collapse: collapse;" cellpadding="8">
        <tr style="text-align: left; border-bottom: 1px solid #9ca3af;"><th scope="col">Chapter</th><th scope="col" style="text-align: right;">Marks</th><th scope="col" style="text-align: right;">%</th></tr>
        @foreach ($attempts as $a)
            <tr style="border-bottom: 1px solid #e5e7eb;"><td>{{ $a->exam->topic?->name ?? $a->exam->title }}<br><span style="color: #6b7280;">{{ $a->exam->topic?->subject }}</span></td><td style="text-align: right;">{{ (float) $a->marks_awarded }} of {{ (float) $a->marks_available }}</td><td style="text-align: right;"><strong>{{ $a->percentage() }}%</strong></td></tr>
        @endforeach
    </table>
    <p style="margin-top: 24px;"><a href="{{ $url }}">See the answers and every earlier report</a> (you need to sign in)</p>
    <p style="color: #6b7280; font-size: 13px;">You get this because you are {{ $student->name }}'s verified guardian on Education.</p>
</body>
</html>
