<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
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
        // Confirming an email makes the account its owner's: the school that
        // made it can no longer reset it (StudentAccountService).
        static::saving(function (User $user): void {
            if ($user->isDirty('email_verified_at') && $user->email_verified_at !== null) {
                $user->managed_by_school_id = null;
            }
        });
    }

    /** A school made this sign-in and can still get into it (LimitSchoolMadeAccounts). */
    public function isSchoolMade(): bool
    {
        return $this->managed_by_school_id !== null;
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
