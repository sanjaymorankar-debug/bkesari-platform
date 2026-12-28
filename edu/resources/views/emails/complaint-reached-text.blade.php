{!! $copy ? 'Copy for review' : 'Action needed by '.$due !!}

{!! $copy ? "This complaint is with the {$authority}, who has until {$due}. You have a copy so that you can review what is done." : "This complaint has reached you as {$authority}. If it is not finished by {$due}, it goes to the next authority." !!}

Complaint: {!! $complaint->complaint_number !!}
School: {!! $complaint->school->name !!}
District: {!! $complaint->district->name !!}, {!! $complaint->state->name !!}
About: {!! $complaint->category->name !!}
How serious: {!! ucfirst($complaint->severity) !!}
From: Anonymous verified {!! $complaint->submitted_role !!}

Read the complaint (you need to sign in):
{!! $url !!}

Education keeps the name of the person who complained private. Please do not try to find out who it is.
