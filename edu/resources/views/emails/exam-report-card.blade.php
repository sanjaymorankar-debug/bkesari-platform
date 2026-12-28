<!DOCTYPE html>
<html lang="en">
<body style="font-family: sans-serif; color: #1f2937; max-width: 560px; margin: 0 auto; padding: 24px;">
    <h2 style="margin-bottom: 4px;">{{ $attempt->student->name }}</h2>
    <p style="margin-top: 0;">{{ $attempt->exam->title }}, Std {{ $attempt->exam->standard }}. Submitted {{ $attempt->submitted_at->timezone('Asia/Kolkata')->format('j M Y') }}.</p>
    <p style="font-size: 24px; margin-bottom: 4px;"><strong>{{ (float) $attempt->marks_awarded }} of {{ (float) $attempt->marks_available }} marks</strong> ({{ $attempt->percentage() }}%)</p>
    <p style="margin-top: 0;">{{ $attempt->correct_count }} correct, {{ $attempt->partly_correct_count }} partly correct, {{ $attempt->incorrect_count }} incorrect, {{ $attempt->unanswered_count }} not answered.</p>
    @if ($attempt->level_reached) <p style="margin-top: 0;">Level reached: <strong>{{ App\Models\ExamQuestion::LEVELS[$attempt->level_reached] }}</strong>. The questions got harder or easier with the answers.</p> @endif
    <table style="width: 100%; border-collapse: collapse;" cellpadding="8">
        <tr style="text-align: left; border-bottom: 1px solid #9ca3af;"><th scope="col">Subject and topic</th><th scope="col" style="text-align: right;">Marks</th><th scope="col" style="text-align: right;">%</th></tr>
        @foreach ($subjects as $subject => $score)
            <tr style="background: #f3f4f6;"><td><strong>{{ $subject }}</strong></td><td style="text-align: right;"><strong>{{ $score['marks'] }} of {{ $score['full'] }}</strong></td><td style="text-align: right;"><strong>{{ $score['percent'] }}%</strong></td></tr>
            @if ($score['topics']->count() > 1)
                @foreach ($score['topics'] as $topic => $part)
                    <tr style="border-bottom: 1px solid #e5e7eb;"><td style="padding-left: 20px;">{{ $topic }}</td><td style="text-align: right;">{{ $part['marks'] }} of {{ $part['full'] }}</td><td style="text-align: right;">{{ $part['percent'] }}%</td></tr>
                @endforeach
            @endif
        @endforeach
    </table>
    <p style="margin-top: 24px;"><a href="{{ $url }}">See every question and answer</a> (you need to sign in)</p>
    <p style="color: #6b7280; font-size: 13px;">You get this because you are {{ $attempt->student->name }}'s verified guardian on Education.</p>
</body>
</html>
