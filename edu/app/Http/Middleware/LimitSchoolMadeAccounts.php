<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a sign-in made by a school can open.
 *
 * The school knows the first password and can reset it, so it could sign in
 * as the student. Such an account therefore opens only what the school may
 * see anyway. A private complaint, a growth or health record needs
 * an account the school cannot get into: the student confirms an email of
 * their own, and from then on nobody at the school can reset it.
 *
 * The list says what IS open, so a new page is closed until someone decides.
 * A safeguarding report is open on purpose: anyone may make one, and the
 * account cannot read it back afterwards. So are ratings of teachers and the
 * school (owner's decision, 28 Dec 2026: every student rates). They carry no
 * name and the account cannot read them back either.
 */
class LimitSchoolMadeAccounts
{
    private const OPEN = [
        'home', 'schools.index', 'schools.show', 'schools.register', 'improvement.show', 'benchmarks.index', 'shell.me', 'invitations.show',
        'dashboard', 'dashboard.student', 'school-erp.*', 'competitive-exams.*', 'notifications.index', 'profile',
        'help', 'safeguarding.report', 'account.*', 'ratings.index', 'teacher-feedback.create', 'feedback.create', 'logout', 'password.confirm', 'verification.*', 'verify',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // A Livewire update carries a signed copy of a page this check let through.
        if ($user === null || $request->route()?->getName() === null || $request->hasHeader('X-Livewire') || $request->expectsJson()) {
            return $next($request);
        }

        if ($user->password_change_required && ! $request->routeIs('account.password', 'logout')) {
            return redirect()->route('account.password');
        }

        if ($user->isSchoolMade() && ! $request->routeIs(...self::OPEN)) {
            return redirect()->route('account.own');
        }

        return $next($request);
    }
}
