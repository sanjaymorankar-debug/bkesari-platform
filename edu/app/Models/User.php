<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\HubNotice;
use App\Support\StudentLogins;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'mobile', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'password_change_required' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // The database would take a child's marks, answers and attendance with
        // the account, so whoever deletes one is stopped here.
        static::deleting(function (User $user): void {
            if ($user->keepsSchoolHistory()) {
                throw new \DomainException('This account carries school history and cannot be deleted.');
            }
        });

        // Confirming an email makes the account its owner's: the school that
        // made it can no longer reset it (StudentAccountService).
        static::saving(function (User $user): void {
            if ($user->isDirty('email_verified_at') && $user->email_verified_at !== null) {
                $user->managed_by_school_id = null;
            }

            // The bkesari hub has a session of its own for a student whose
            // school made the sign-in: it hears of a new password, and of the
            // student's own email, from here (HubNotice).
            if (! $user->exists || $user->hub_user_id === null || ! StudentLogins::isStudentAddress($user->getOriginal('email'))) {
                return;
            }

            if ($user->isDirty('email') && ! StudentLogins::isStudentAddress($user->email)) {
                $user->hub_user_id = null;
                app(HubNotice::class)->ownEmail($user->email);
            } elseif ($user->isDirty('password')) {
                app(HubNotice::class)->passwordChanged($user->hub_user_id);
            }
        });
    }

    /** A student, now or before, or a teacher whose classes' reports would lose a subject. */
    public function keepsSchoolHistory(): bool
    {
        return $this->hasRole('student')
            || ClassEnrolment::where('student_user_id', $this->id)->exists()
            || ExamAttempt::where('student_user_id', $this->id)->exists()
            || ClassTeaching::where('teacher_user_id', $this->id)->exists();
    }

    /** A school made this sign-in and can still get into it (LimitSchoolMadeAccounts). */
    public function isSchoolMade(): bool
    {
        return $this->managed_by_school_id !== null;
    }

    public function managingSchool(): BelongsTo
    {
        return $this->belongsTo(School::class, 'managed_by_school_id');
    }

    public function parentProfile(): HasOne
    {
        return $this->hasOne(ParentProfile::class);
    }

    public function studentProfile(): HasOne
    {
        return $this->hasOne(StudentProfile::class);
    }

    public function teacherProfile(): HasOne
    {
        return $this->hasOne(TeacherProfile::class);
    }

    public function schoolStaffAssignments(): HasMany
    {
        return $this->hasMany(SchoolStaff::class);
    }

    public function officerJurisdictions(): HasMany
    {
        return $this->hasMany(OfficerJurisdiction::class);
    }

    public function anonymousIdentities(): HasMany
    {
        return $this->hasMany(AnonymousIdentity::class);
    }

    public function receivedTeacherFeedback(): HasMany
    {
        return $this->hasMany(TeacherFeedback::class, 'teacher_user_id');
    }

    public function effectivenessScores(): HasMany
    {
        return $this->hasMany(TeacherEffectivenessScore::class, 'teacher_user_id');
    }

    /**
     * Stable per-school pseudonym for this user, created on first use.
     * This is the only bridge between a real identity and the anonymized
     * complaint/feedback tables — see AnonymousIdentity.
     */
    public function anonymousRefFor(School $school, string $context): string
    {
        return AnonymousIdentity::firstOrCreate(
            ['user_id' => $this->id, 'school_id' => $school->id, 'context' => $context],
            ['anonymous_ref' => AnonymousIdentity::generateRef()]
        )->anonymous_ref;
    }
}
