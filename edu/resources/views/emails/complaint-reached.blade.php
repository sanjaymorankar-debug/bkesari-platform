<!DOCTYPE html>
<html lang="en">
<body style="font-family: sans-serif; color: #1f2937; max-width: 560px; margin: 0 auto; padding: 24px;">
    <h2 style="margin-bottom: 4px;">{{ $copy ? 'Copy for review' : 'Action needed by '.$due }}</h2>
    <p style="margin-top: 0;">{{ $copy ? "This complaint is with the {$authority}, who has until {$due}. You have a copy so that you can review what is done." : "This complaint has reached you as {$authority}. If it is not finished by {$due}, it goes to the next authority." }}</p>
    <table style="width: 100%; border-collapse: collapse;" cellpadding="8">
        @foreach (['Complaint' => $complaint->complaint_number, 'School' => $complaint->school->name, 'District' => $complaint->district->name.', '.$complaint->state->name, 'About' => $complaint->category->name, 'How serious' => ucfirst($complaint->severity), 'From' => 'Anonymous verified '.$complaint->submitted_role] as $k => $v)
            <tr style="border-bottom: 1px solid #e5e7eb;"><th scope="row" style="text-align: left; font-weight: normal; color: #6b7280;">{{ $k }}</th><td>{{ $v }}</td></tr>
        @endforeach
    </table>
    <p style="margin-top: 24px;"><a href="{{ $url }}">Read the complaint{{ $copy ? '' : ' and write what you did' }}</a> (you need to sign in)</p>
    <p style="color: #6b7280; font-size: 13px;">Education keeps the name of the person who complained private. Please do not try to find out who it is.</p>
</body>
</html>
