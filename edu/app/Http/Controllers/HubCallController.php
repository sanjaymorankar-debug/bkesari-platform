<?php

namespace App\Http\Controllers;

use App\Models\Invitation;
use App\Models\User;
use App\Rules\NotReservedEmail;
use App\Services\EmailSignIn;
use App\Support\StudentLogins;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Questions only the bkesari hub may ask (D-053, docs/design/bkesari-id.md
 * section 5; App\Http\Middleware\VerifyHubCall checks the signature). Nothing
 * here signs anyone in or changes anything: the hub decides, and its signed
 * identity headers do the rest (HubIdentitySignIn).
 */
class HubCallController extends Controller
{
    /** Is this the password of a sign-in that a verified school made? The hub counts the tries. */
    public function schoolSignIn(Request $request): JsonResponse
    {
        $login = StudentLogins::username($request->string('login')->toString());
        $password = $request->string('password')->toString();
        $student = $login === null ? null : User::where('email', StudentLogins::emailFor($login))->whereNotNull('managed_by_school_id')->first();

        // A name nobody has takes as long as a wrong password.
        static $nobody = null;
        $hash = $student?->password ?? ($nobody ??= Hash::make('nobody'));

        if (! Hash::check($password, $hash) || $student === null) {
            return response()->json(['ok' => false, 'reason' => 'credentials']);
        }

        return $student->managingSchool?->recognition_status === 'verified'
            ? response()->json(['ok' => true, 'name' => $student->name])
            : response()->json(['ok' => false, 'reason' => 'school']);
    }

    /** May the person with this confirmed email come in with this invitation, and as what? */
    public function invitation(Request $request): JsonResponse
    {
        $email = EmailSignIn::normalize($request->string('email')->toString());
        $invitation = Invitation::where('token', $request->string('token')->toString())->where('status', 'pending')->with('school')->first();

        $reason = match (true) {
            $invitation === null || ! in_array($invitation->role, ['parent', 'student', 'teacher'], true) || NotReservedEmail::isReserved($email) => 'unknown',
            EmailSignIn::normalize((string) $invitation->email) !== $email => 'email',
            $invitation->school?->recognition_status !== 'verified' => 'school',
            default => null,
        };

        return response()->json($reason !== null ? ['ok' => false, 'reason' => $reason]
            : ['ok' => true, 'role' => $invitation->role, 'school' => $invitation->school->name]);
    }
}
