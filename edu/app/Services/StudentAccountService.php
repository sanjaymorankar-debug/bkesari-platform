<?php

namespace App\Services;

use App\Mail\SignInCodeMail;
use App\Models\AuditLog;
use App\Models\ClassEnrolment;
use App\Models\Invitation;
use App\Models\SchoolClass;
use App\Models\StudentProfile;
use App\Models\StudentSchoolRelationship;
use App\Models\User;
use App\Rules\NotReservedEmail;
use App\Support\Aadhaar;
use App\Support\EndSessions;
use App\Support\SignInCodes;
use App\Support\StudentLogins;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Student accounts made by a school, one at a time or from a file, and how
 * such an account becomes the student's own (LimitSchoolMadeAccounts).
 */
class StudentAccountService
{
    /** One file at a time: each row is several statements in one request. */
    public const MAX_ROWS = 500;

    public const COLUMNS = ['admission_no', 'full_name', 'date_of_birth', 'gender', 'class', 'division', 'roll_no', 'email'];

    public function __construct(
        private readonly SchoolErpAccess $access,
        private readonly SchoolClassService $classes,
    ) {}

    /**
     * @param  array{admission_no: string, full_name: string, date_of_birth: string, gender: string, roll_no?: int|null, email?: string|null}  $data
     *
     * @throws ValidationException
     */
    public function create(User $manager, SchoolClass $class, array $data, ?string $passwordHash = null, bool $notTheSameChild = false): User
    {
        abort_unless($this->access->manages($manager, $class->school_id), 403, 'Only this school’s management can add students.');
        $data = $this->validated($data, $class->school_id);

        if (! $notTheSameChild && ($twin = $this->lookAlike($class->school_id, $data['full_name'], $data['date_of_birth'])) !== null) {
            throw ValidationException::withMessages(['same_child' => $this->sameChild($twin)]);
        }

        return DB::transaction(function () use ($manager, $class, $data, $passwordHash): User {
            $student = new User;
            $student->forceFill([
                'name' => $data['full_name'],
                'email' => $data['email'] ?? StudentLogins::emailFor(StudentLogins::make($data['admission_no'], $class->school_id)),
                // Nobody knows this one: giveSignIn() makes the first usable password.
                'password' => $passwordHash ?? Hash::make(Str::random(64)),
                'managed_by_school_id' => $class->school_id,
                'password_change_required' => true,
            ])->save();
            $student->assignRole('student');

            StudentProfile::create(['user_id' => $student->id, 'date_of_birth' => $data['date_of_birth'], 'gender' => $data['gender']]);

            $link = StudentSchoolRelationship::create([
                'user_id' => $student->id, 'school_id' => $class->school_id, 'class_grade' => $class->name, 'admission_no' => $data['admission_no'],
            ]);
            $link->recordDecision('verified', $manager);

            $this->classes->enrol($manager, $class, $student->id, $data['roll_no'] ?? null);
            AuditLog::record('student.account_created', $manager->id, $student, ['school_id' => $class->school_id]);

            return $student;
        });
    }

    /**
     * A student already at the school with the same name and date of birth:
     * most likely the same child, about to get a second record. The name is
     * compared without capitals or extra spaces.
     */
    public function lookAlike(int $schoolId, string $name, string $dateOfBirth): ?StudentSchoolRelationship
    {
        return StudentSchoolRelationship::where('school_id', $schoolId)->whereIn('status', ['verified', 'pending'])
            ->whereHas('user.studentProfile', fn ($q) => $q->whereDate('date_of_birth', $dateOfBirth))
            ->with('user:id,name')->get()->first(fn (StudentSchoolRelationship $l): bool => self::plainName($l->user->name) === self::plainName($name));
    }

    private static function plainName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    /** The school may reset it until the student confirms an email of their own. */
    public function canGiveSignIn(User $manager, User $student): bool
    {
        return $student->isSchoolMade() && $this->access->manages($manager, $student->managed_by_school_id);
    }

    /** @return array{name: string, login: string, password: string} shown once, kept nowhere */
    public function giveSignIn(User $manager, User $student): array
    {
        abort_unless($this->canGiveSignIn($manager, $student), 403, 'The school cannot change this sign-in.');

        // No letters or numbers that look alike on a printed slip.
        $pick = fn (): string => 'abcdefghjkmnpqrstuvwxyz23456789'[random_int(0, 30)];
        $password = implode('-', array_map(fn (): string => $pick().$pick().$pick().$pick(), range(1, 4)));
        $student->forceFill(['password' => Hash::make($password), 'password_change_required' => true])->save();
        EndSessions::forUser($student);
        AuditLog::record('student.sign_in_given', $manager->id, $student, ['school_id' => $student->managed_by_school_id]);

        return ['name' => $student->name, 'login' => StudentLogins::shown($student->email), 'password' => $password];
    }

    /** Everyone in the class who has not chosen a password yet. @return list<array{name: string, login: string, password: string}> */
    public function giveClassSignIns(User $manager, SchoolClass $class): array
    {
        abort_unless($this->access->manages($manager, $class->school_id), 403);

        return $class->enrolments()->whereNull('ended_on')->orderBy('roll_no')->with('student')->get()
            ->map(fn (ClassEnrolment $e): User => $e->student)
            ->filter(fn (User $s): bool => $s->password_change_required && $this->canGiveSignIn($manager, $s))
            ->map(fn (User $s): array => $this->giveSignIn($manager, $s))->values()->all();
    }

    /** A guardian of this child, who is approved the moment they accept. */
    public function inviteGuardian(User $manager, int $studentUserId, int $schoolId, string $email): Invitation
    {
        abort_unless($this->access->manages($manager, $schoolId), 403);
        $link = StudentSchoolRelationship::where('school_id', $schoolId)->where('user_id', $studentUserId)->where('status', 'verified')->with('user')->firstOrFail();

        if (EmailSignIn::normalize($email) === EmailSignIn::normalize((string) $manager->email)) {
            throw ValidationException::withMessages(['guardianEmail' => 'You cannot invite your own address. Another member of staff has to decide your own link to a child.']);
        }

        $invitation = Invitation::create([
            'school_id' => $schoolId, 'invited_by_user_id' => $manager->id, 'email' => $email, 'role' => 'parent',
            'student_name' => $link->user->name, 'student_user_id' => $studentUserId, 'token' => Invitation::generateToken(), 'status' => 'pending',
        ]);
        AuditLog::record('invitation.created', $manager->id, $invitation, ['school_id' => $schoolId, 'role' => 'parent', 'email' => $email, 'student_user_id' => $studentUserId]);

        return $invitation;
    }

    // ---------- import ----------

    /**
     * Reads a CSV file and says what is wrong with each row. Nothing is saved.
     *
     * @return array{errors: list<array{row: int, name: string, problem: string}>, rows: list<array<string, mixed>>}
     */
    public function readFile(User $manager, int $schoolId, string $csv, bool $notTheSameChild = false): array
    {
        abort_unless($this->access->manages($manager, $schoolId), 403, 'Only this school’s management can import students.');
        $lines = $this->csv($csv);
        $head = array_map(fn ($h): string => str_replace(' ', '_', mb_strtolower(trim((string) $h))), $lines[0] ?? []);
        $missing = array_diff(array_diff(self::COLUMNS, ['roll_no', 'email', 'division']), $head);

        $error = match (true) {
            count($lines) < 2 => 'No rows were found. The first row must have the column names.',
            $missing !== [] => 'These columns are missing: '.implode(', ', $missing).'.',
            count($lines) - 1 > self::MAX_ROWS => 'Import up to '.self::MAX_ROWS.' students at a time.',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['file' => $error]);
        }

        $classes = $this->access->classesFor($manager, $schoolId)->with(['enrolments' => fn ($q) => $q->whereNull('ended_on')])->get();
        $byName = $classes->keyBy(fn (SchoolClass $c): string => mb_strtolower($c->label()));
        $rolls = $classes->mapWithKeys(fn (SchoolClass $c): array => [$c->id => array_fill_keys($c->enrolments->pluck('roll_no')->all(), true)])->all();
        $used = $classes->mapWithKeys(fn (SchoolClass $c): array => [$c->id => $c->enrolments->count()])->all();
        $seen = $children = [];
        $errors = $rows = [];

        foreach (array_slice($lines, 1, null, true) as $i => $line) {
            $cell = fn (string $column): string => ($at = array_search($column, $head, true)) === false ? '' : trim((string) ($line[$at] ?? ''));
            $problems = [];
            $data = [
                'admission_no' => $cell('admission_no'), 'full_name' => $cell('full_name'), 'date_of_birth' => $this->date($cell('date_of_birth')),
                'gender' => mb_strtolower($cell('gender')), 'roll_no' => $cell('roll_no') === '' ? null : $cell('roll_no'), 'email' => mb_strtolower($cell('email')) ?: null,
            ];

            if (Aadhaar::appearsIn(implode("\n", array_map('strval', $line)))) {
                // Not repeated back, not even the name: the number could be in that cell.
                $errors[] = ['row' => $i + 1, 'name' => '', 'problem' => 'A cell looks like an Aadhaar number. Take it out of the file.'];

                continue;
            }

            try {
                $data = $this->validated($data, $schoolId);
            } catch (ValidationException $e) {
                $problems = array_merge(...array_values($e->errors()));
            }

            foreach (['admission_no' => 'Admission number', 'email' => 'Email'] as $key => $label) {
                $value = mb_strtolower((string) ($data[$key] ?? ''));

                if ($value !== '' && isset($seen[$key][$value])) {
                    $problems[] = "{$label} {$value} is in this file twice.";
                }

                $seen[$key][$value] = true;
            }

            if (! $notTheSameChild && $problems === []) {
                $who = self::plainName($data['full_name']).'|'.$data['date_of_birth'];

                if (isset($children[$who])) {
                    $problems[] = "The same name and date of birth are in row {$children[$who]} too.";
                } elseif (($twin = $this->lookAlike($schoolId, $data['full_name'], $data['date_of_birth'])) !== null) {
                    $problems[] = $this->sameChild($twin);
                }

                $children[$who] ??= $i + 1;
            }

            $class = $byName->get(mb_strtolower($cell('class').' '.($cell('division') ?: 'A')));

            if ($class === null) {
                $problems[] = 'Class “'.$cell('class').' '.($cell('division') ?: 'A').'” is not set up.';
            } else {
                if (++$used[$class->id] > $class->seats) {
                    $problems[] = "Class {$class->label()} has no free seat for this row.";
                }

                $roll = (int) ($data['roll_no'] ?? 0);

                if ($roll > 0 && isset($rolls[$class->id][$roll])) {
                    $problems[] = "Roll number {$roll} is already used in class {$class->label()}.";
                }

                $rolls[$class->id][$roll] = true;
            }

            $problems === []
                ? $rows[] = [...$data, 'class_id' => $class->id, 'class' => $class->label()]
                : array_push($errors, ...array_map(fn (string $p): array => ['row' => $i + 1, 'name' => $cell('full_name'), 'problem' => $p], $problems));
        }

        return ['errors' => $errors, 'rows' => $rows];
    }

    /** All rows or none. @return int how many students were added */
    public function import(User $manager, int $schoolId, string $csv, bool $notTheSameChild = false): int
    {
        $read = $this->readFile($manager, $schoolId, $csv, $notTheSameChild);

        if ($read['errors'] !== []) {
            throw ValidationException::withMessages(['file' => 'Some rows need correcting first.']);
        }

        // One unusable password for the whole file: hashing one for every row
        // would take minutes, and nobody can sign in with it anyway.
        $hash = Hash::make(Str::random(64));
        $rows = $read['rows'];
        // Fixed roll numbers first, so a free one never takes theirs.
        usort($rows, fn (array $a, array $b): int => ($b['roll_no'] !== null) <=> ($a['roll_no'] !== null));

        DB::transaction(function () use ($manager, $schoolId, $rows, $hash): void {
            $classes = SchoolClass::where('school_id', $schoolId)->findMany(array_unique(array_column($rows, 'class_id')))->keyBy('id');

            foreach ($rows as $row) {
                // readFile() has just looked for the same child twice.
                $this->create($manager, $classes[$row['class_id']], $row, $hash, true);
            }

            AuditLog::record('student.import', $manager->id, null, ['school_id' => $schoolId, 'students' => count($rows)]);
        });

        return count($rows);
    }

    // ---------- making the account the student's own ----------

    /**
     * Sends a code to an address the student says is theirs. The account
     * keeps its old sign-in until the code comes back.
     *
     * @return array{status: 'sent'|'throttled'|'unavailable'|'failed', code?: string}
     */
    public function sendOwnEmailCode(User $student, string $email, string $ip): array
    {
        $signIn = app(EmailSignIn::class);

        if (! $signIn->available()) {
            return ['status' => 'unavailable'];
        }

        if ($this->codes()->throttle($email, EmailSignIn::SENDS_PER_EMAIL, EmailSignIn::SEND_WINDOW_SECONDS, $ip, EmailSignIn::SENDS_PER_ADDRESS, EmailSignIn::ADDRESS_WINDOW_SECONDS) !== null) {
            return ['status' => 'throttled'];
        }

        $code = $this->codes()->issue($email, $student->id);

        if ($signIn->mode() === EmailSignIn::MODE_SCREEN) {
            return ['status' => 'sent', 'code' => $code];
        }

        try {
            Mail::to($email)->locale(app()->getLocale())->send(new SignInCodeMail($code));
        } catch (Throwable $e) {
            $this->codes()->forget($email);
            Log::warning('Own email: the code could not be sent: '.$e::class);

            return ['status' => 'failed'];
        }

        return ['status' => 'sent'];
    }

    /** True when the code was right and the account is now the student's own. */
    public function confirmOwnEmail(User $student, string $email, string $code, string $newPassword): bool
    {
        $result = $this->codes()->verify($email, $code);

        if ($result['status'] !== 'ok' || $result['userId'] !== $student->id || User::where('email', $email)->whereKeyNot($student->id)->exists()) {
            return false;
        }

        DB::transaction(function () use ($student, $email, $newPassword): void {
            // The password changes too: the school may have made the old one.
            $student->forceFill(['email' => $email, 'email_verified_at' => now(), 'password' => Hash::make($newPassword), 'password_change_required' => false])->save();
            EndSessions::forUser($student);
        });

        return true;
    }

    private function sameChild(StudentSchoolRelationship $twin): string
    {
        return "{$twin->user->name}, born the same day, is already at this school".($twin->admission_no ? " with admission number {$twin->admission_no}" : '')
            .($twin->status === 'pending' ? ' (waiting for approval)' : '').'. This looks like the same child.';
    }

    private function codes(): SignInCodes
    {
        return new SignInCodes('own-email');
    }

    /** @throws ValidationException */
    private function validated(array $data, int $schoolId): array
    {
        return Validator::make($data, [
            'admission_no' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9 \/.-]*$/',
                function (string $attribute, mixed $value, \Closure $fail) use ($schoolId): void {
                    $taken = StudentSchoolRelationship::where('school_id', $schoolId)->whereRaw('lower(admission_no) = ?', [mb_strtolower((string) $value)])->exists()
                        || User::where('email', StudentLogins::emailFor(StudentLogins::make((string) $value, $schoolId)))->exists();
                    ! $taken || $fail("Admission number {$value} is already used.");
                }],
            'full_name' => ['required', 'string', 'min:2', 'max:120'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before:today', 'after:'.Carbon::now()->subYears(100)->toDateString()],
            'gender' => ['required', 'in:male,female,other'],
            'roll_no' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'email' => ['nullable', 'email', 'max:255', new NotReservedEmail, Rule::unique('users', 'email')],
        ], [
            'date_of_birth.*' => 'Date of birth must be a real past date, like 2012-04-09 or 09/04/2012.',
            'gender.in' => 'Gender must be male, female or other.',
            'email.unique' => 'An account already has this email. That student asks to join the school from their own account.',
            'admission_no.regex' => 'Admission number can have letters, numbers, spaces, and the signs / . -',
        ])->validate();
    }

    /** 2012-04-09 or 09/04/2012, as Y-m-d; anything else comes back as it was and fails the check. */
    private function date(string $value): string
    {
        return preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/', $value, $m) === 1 ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : $value;
    }

    /** @return list<list<string|null>> rows with something in them */
    private function csv(string $text): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $text));
        rewind($stream);
        $rows = [];

        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            if (array_filter($row, fn ($cell): bool => trim((string) $cell) !== '') !== []) {
                $rows[] = $row;
            }
        }

        fclose($stream);

        return $rows;
    }
}
