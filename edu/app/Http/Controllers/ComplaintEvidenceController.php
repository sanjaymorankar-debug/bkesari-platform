<?php

namespace App\Http\Controllers;

use App\Models\Complaint;
use App\Models\ComplaintEvidence;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Evidence files live on the private local disk, never public/storage —
 * every download goes through this policy-checked controller instead of a
 * direct URL (spec section AM: "uploaded files must not become publicly
 * accessible").
 */
class ComplaintEvidenceController extends Controller
{
    public function __invoke(Complaint $complaint, ComplaintEvidence $evidence): StreamedResponse
    {
        // The base Controller has had no authorize() since Laravel 11, so
        // calling it made every download a 500.
        Gate::authorize('view', $complaint);

        abort_unless($evidence->complaint_id === $complaint->id, 404);

        // The name a person gave their file can carry their own, so only they get it back.
        $name = $complaint->isSubmitter(Auth::id()) ? $evidence->original_filename
            : 'evidence-'.$evidence->id.'.'.pathinfo($evidence->stored_filename, PATHINFO_EXTENSION);

        return Storage::disk($evidence->disk)->download($evidence->stored_filename, $name);
    }
}
