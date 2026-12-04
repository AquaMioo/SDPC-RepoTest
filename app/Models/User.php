<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Concerns\HasTeams;
use App\Contracts\StudentVerifier;
use App\Enums\AgreementStatus;
use App\Enums\ApplicationStatus;
use App\Enums\CredentialStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Enums\VerificationStatus;
use App\Support\GcashNumber;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string $email
 * @property UserRole $role
 * @property UserStatus $status
 * @property Carbon|null $restricted_at
 * @property Carbon|null $last_seen_at
 * @property string|null $active_session_token
 * @property Carbon|null $email_verified_at
 * @property string|null $password
 * @property string|null $google_id
 * @property string|null $google_email
 * @property string|null $microsoft_id
 * @property string|null $avatar
 * @property string|null $avatar_path
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property bool $has_completed_onboarding
 * @property bool $has_completed_profile
 * @property string|null $remember_token
 * @property int|null $current_team_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team|null $currentTeam
 * @property-read Collection<int, Team> $ownedTeams
 * @property-read Collection<int, Membership> $teamMemberships
 * @property-read Collection<int, Team> $teams
 * @property-read StudentProfile|null $studentProfile
 * @property-read Collection<int, Application> $applications
 * @property-read Collection<int, StudentCredential> $studentCredentials
 * @property-read Collection<int, Agreement> $agreements
 * @property-read Collection<int, StudentVerification> $studentVerifications
 * @property-read Collection<int, Appeal> $appeals
 * @property-read Appeal|null $latestAppeal
 */
#[Fillable(['name', 'first_name', 'last_name', 'email', 'password', 'google_id', 'avatar', 'current_team_id'])]
#[Hidden(['password', 'google_id', 'google_email', 'microsoft_id', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'active_session_token', 'gcash_number'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasTeams, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * How long after its last request an account still counts as here.
     *
     * Long enough to cover reading a page without clicking anything, short
     * enough that somebody who walked away stops showing as present.
     */
    public const PRESENCE_WINDOW_MINUTES = 5;

    /**
     * The model's default attribute values.
     *
     * Role and status are deliberately kept out of the fillable attributes so
     * they can never be mass assigned from user input. New accounts start with
     * the default role and status and must be changed explicitly — the sign up
     * form's role choice is applied in CreateNewUser, and status is only ever
     * moved by an administrator.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => UserRole::Student->value,
        'status' => UserStatus::Pending->value,
        /* The first-login walkthrough is still to come (owner, 2026-10-18). */
        'has_completed_onboarding' => false,
        /* A student's Description and skills are still to come (spec 2026-12-03). */
        'has_completed_profile' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'status' => UserStatus::class,
            'restricted_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'gcash_number' => 'encrypted',
            'has_completed_onboarding' => 'boolean',
            'has_completed_profile' => 'boolean',
        ];
    }

    /**
     * Determine if the user has any of the given roles.
     */
    public function hasRole(UserRole ...$roles): bool
    {
        return in_array($this->role, $roles, strict: true);
    }

    /**
     * Determine if the user is an administrator.
     */
    public function isAdmin(): bool
    {
        return $this->hasRole(UserRole::Admin);
    }

    /**
     * Determine if the user acts on the client side of the platform.
     */
    public function isClient(): bool
    {
        return $this->hasRole(UserRole::Client);
    }

    /**
     * Determine if the user acts on the student side of the platform.
     */
    public function isStudent(): bool
    {
        return $this->hasRole(UserRole::Student);
    }

    /**
     * Determine if the account has been deactivated by an administrator.
     *
     * It can still sign in, but only Settings and the appeal are open to it.
     */
    public function isDeactivated(): bool
    {
        return $this->status->confinesToSettings();
    }

    /**
     * Whether this is a client account that has no password yet.
     *
     * A client who signs up with "Continue with Google" never chooses one
     * (CreateNewUser). They use the platform normally and create their first
     * password under Settings → Security (spec 2026-12-04): there is no
     * current password to ask for, so that screen and the password form skip
     * it for this account only. Once saved, the account is an ordinary one.
     * Students without a password keep their own route (PasswordSetupController).
     */
    public function needsFirstPassword(): bool
    {
        return $this->hasRole(UserRole::Client) && $this->password === null;
    }

    /**
     * Whether this is a student account a teammate made for them that they never finished.
     *
     * Before 2026-12-04, Add Teammates turned a school email nobody had
     * registered into a passwordless account seated on the inviter's team.
     * Nobody ever chose its password or its owner's own name for it. Such an
     * account has no password, no Google or Microsoft sign-in, and owns no
     * team (registration always makes one). Its owner completes it on the
     * sign up screen, proving the address the usual way, and keeps its team
     * and role (RegistrationController, FinishInvitedAccount).
     */
    public function awaitsRegistration(): bool
    {
        return $this->isStudent()
            && ! $this->isDeactivated()
            && $this->password === null
            && $this->google_id === null
            && $this->microsoft_id === null
            && ! $this->ownedTeams()->exists();
    }

    /**
     * Determine if the student still has to complete their profile.
     *
     * A student needs a Description and at least one skill before the rest
     * of the platform opens (spec 2026-12-03): until then only their profile
     * and Settings are reachable (RequireCompleteStudentProfile) and no
     * notification reaches them (SuppressNotificationsUntilProfileComplete).
     */
    public function mustCompleteProfile(): bool
    {
        return $this->isStudent() && ! $this->has_completed_profile;
    }

    /**
     * Record whether the student's profile now holds both required sections.
     *
     * Called whenever the profile is saved, so finishing it unlocks the
     * platform on the very next response, and emptying it locks it again.
     *
     * @return bool Whether the profile is complete.
     */
    public function syncProfileCompletion(): bool
    {
        if (! $this->isStudent()) {
            return false;
        }

        $complete = StudentProfile::query()
            ->where('user_id', $this->id)
            ->first()
            ?->isComplete() ?? false;

        if ($this->has_completed_profile !== $complete) {
            $this->forceFill(['has_completed_profile' => $complete])->save();
        }

        return $complete;
    }

    /**
     * Stamp restricted_at every time the account is deactivated (or put
     * under monitoring), from whichever screen does it. Appeals filed before
     * the stamp answered an earlier decision and never resurface (owner,
     * 2026-10-09).
     */
    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->isDirty('status') && ($user->status->restrictsActions() || $user->status->confinesToSettings())) {
                $user->restricted_at = now();
            }
        });
    }

    /**
     * Whether this account is here right now.
     *
     * Presence is a heartbeat, not a socket: TouchLastSeen stamps the column
     * as the account moves around, and the logout listener nulls it. Null is
     * therefore "signed out" and reads as away immediately, while a stale
     * stamp is somebody who shut the laptop without signing out and falls off
     * once the window passes.
     *
     * A window rather than an exact value because the stamp is only written
     * once a minute — writing on every request would put an UPDATE behind
     * every page view for a figure nobody reads that precisely.
     */
    public function isOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->greaterThan(
                now()->subMinutes(self::PRESENCE_WINDOW_MINUTES),
            );
    }

    /**
     * The credential documents this student has submitted.
     *
     * @return HasMany<StudentCredential, $this>
     */
    public function studentCredentials(): HasMany
    {
        return $this->hasMany(StudentCredential::class);
    }

    /**
     * The most recent credential submission, if any.
     *
     * @return HasOne<StudentCredential, $this>
     */
    public function latestStudentCredential(): HasOne
    {
        return $this->hasOne(StudentCredential::class)->latestOfMany();
    }

    /**
     * Determine if this account must submit a credential document.
     */
    public function requiresCredentialVerification(): bool
    {
        return $this->hasRole(UserRole::Student);
    }

    /**
     * Determine if the account has proved what it claims to be.
     *
     * Until this is true the account is read only: it may look around its
     * module but not post work, hire anyone, or apply for anything. A student
     * proves it with an accepted credential document, a client with an
     * accepted business permit. Administrators have nothing to prove.
     */
    public function isVerifiedForOperating(): bool
    {
        return match ($this->role) {
            UserRole::Admin => true,
            UserRole::Student => $this->hasPassedStudentVerification(),
            UserRole::Client => $this->currentTeam?->clientProfile?->isVerified() ?? false,
        };
    }

    /**
     * Whether the automated check has confirmed this student is enrolled.
     *
     * The provider decides, not an administrator — nobody on this platform
     * reviews enrolment documents by hand any more.
     *
     * When no provider is configured there is nothing to decide with, and a
     * gate that can never open is worse than no gate: it would leave every
     * student permanently unable to apply or be hired. So an unconfigured
     * platform does not gate students at all, and switching a provider on is
     * what starts enforcing this.
     */
    public function hasPassedStudentVerification(): bool
    {
        if (! app(StudentVerifier::class)->isAvailable()) {
            return true;
        }

        return $this->latestStudentVerification?->status === VerificationStatus::Verified;
    }

    /**
     * The most recent automated verification attempt.
     *
     * @return HasOne<StudentVerification, $this>
     */
    public function latestStudentVerification(): HasOne
    {
        return $this->hasOne(StudentVerification::class)->latestOfMany();
    }

    /**
     * The picture to draw for this account, or null to fall back to initials.
     *
     * An uploaded picture wins over the one Google supplies, because the
     * upload is a deliberate choice and the Google URL is simply whatever the
     * provider last handed over.
     */
    public function avatarUrl(): ?string
    {
        if ($this->avatar_path !== null) {
            return Storage::disk('public')->url($this->avatar_path);
        }

        return $this->avatar;
    }

    /**
     * Get the student profile, if the user is a student.
     *
     * @return HasOne<StudentProfile, $this>
     */
    public function studentProfile(): HasOne
    {
        return $this->hasOne(StudentProfile::class);
    }

    /**
     * Get the applications the user has made to projects.
     *
     * @return HasMany<Application, $this>
     */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /**
     * Get the contracts the student is a party to.
     *
     * @return HasMany<Agreement, $this>
     */
    public function agreements(): HasMany
    {
        /* Named for the role it plays, so the column has to be spelled out. */
        return $this->hasMany(Agreement::class, 'student_id');
    }

    /**
     * Determine if the account is a party to a contract between a client and a student.
     *
     * The same two sides AgreementPolicy::partyFor recognises: the signing
     * student, or anyone on the client's business team. A contract still being
     * negotiated, signed or completed counts; a cancelled or superseded version
     * does not. Deleting the account would hard-delete the contract, so it is
     * kept from being deleted instead.
     */
    public function hasContract(): bool
    {
        return Agreement::query()
            ->whereIn('status', [
                AgreementStatus::Draft,
                AgreementStatus::AwaitingSignatures,
                AgreementStatus::Active,
                AgreementStatus::Completed,
            ])
            ->where(fn (Builder $query) => $query
                ->where('student_id', $this->id)
                ->orWhereIn('team_id', $this->teamMemberships()->select('team_id')))
            ->exists();
    }

    /**
     * Determine if the account is a party to a contract that is still running.
     *
     * What stops a person deleting their own account (Settings): a contract
     * being negotiated, awaiting signatures or active — work somebody is still
     * relying on. A COMPLETED one does not count. It used to (hasContract()
     * includes Completed), so anybody who had ever finished a project was told
     * an existing project still had to be completed and could never leave.
     * Deleting then removes the completed records with the account, which the
     * confirmation dialog says before anything happens.
     *
     * Same two sides as hasContract(): the signing student, or anyone on the
     * client's business team.
     */
    public function hasOngoingContract(): bool
    {
        return Agreement::query()
            ->whereIn('status', [
                AgreementStatus::Draft,
                AgreementStatus::AwaitingSignatures,
                AgreementStatus::Active,
            ])
            ->where(fn (Builder $query) => $query
                ->where('student_id', $this->id)
                ->orWhereIn('team_id', $this->teamMemberships()->select('team_id')))
            ->exists();
    }

    /**
     * Determine if the account has registered a GCash number in Settings.
     */
    public function hasGcashAccount(): bool
    {
        return filled($this->gcash_number);
    }

    /**
     * Get the registered GCash number as every screen shows it: 09******297.
     */
    public function maskedGcashNumber(): ?string
    {
        return GcashNumber::mask($this->gcash_number);
    }

    /**
     * Get the appeals this account has filed against decisions about it.
     *
     * @return HasMany<Appeal, $this>
     */
    public function appeals(): HasMany
    {
        return $this->hasMany(Appeal::class);
    }

    /**
     * Get the most recent appeal, whether or not it has been decided.
     *
     * @return HasOne<Appeal, $this>
     */
    public function latestAppeal(): HasOne
    {
        return $this->hasOne(Appeal::class)->latestOfMany();
    }

    /**
     * Get the appeal answering the decision standing now, if one was filed.
     *
     * The latest appeal, unless it predates the latest deactivation: then it
     * answered an earlier decision, is resolved, and must not resurface.
     */
    public function currentAppeal(): ?Appeal
    {
        $appeal = $this->latestAppeal;

        if ($appeal === null || ($this->restricted_at !== null && $appeal->created_at?->lt($this->restricted_at))) {
            return null;
        }

        return $appeal;
    }

    /**
     * Get the ratings clients gave this student on completed builds.
     *
     * @return HasMany<ProjectRating, $this>
     */
    public function ratingsReceived(): HasMany
    {
        return $this->hasMany(ProjectRating::class, 'student_id');
    }

    /**
     * Determine if an appeal from this account is waiting on an administrator.
     *
     * One open appeal at a time: filing again while the first is unread lets
     * an account bury its own queue position, and says nothing new.
     */
    public function hasPendingAppeal(): bool
    {
        return $this->appeals()->pending()->exists();
    }

    /**
     * Determine if the account is in a state there is anything to appeal.
     *
     * Pending and approved accounts have had no decision taken against them,
     * so there is nothing for them to answer.
     */
    public function mayAppeal(): bool
    {
        return $this->status->restrictsActions() || $this->isDeactivated();
    }

    /**
     * Get the third-party verifications held against this account.
     *
     * @return HasMany<StudentVerification, $this>
     */
    public function studentVerifications(): HasMany
    {
        return $this->hasMany(StudentVerification::class);
    }

    /**
     * Determine if the student may wear a verified badge.
     *
     * Two independent paths earn it and neither is required: an administrator
     * accepting the uploaded credential, or the optional third-party check
     * coming back verified. This is presentation only — what a student may
     * actually do is still decided by isVerifiedForOperating().
     */
    public function isVerifiedStudent(): bool
    {
        if ($this->latestStudentCredential?->status === CredentialStatus::Verified) {
            return true;
        }

        return $this->studentVerifications
            ->contains(fn (StudentVerification $verification): bool => $verification->isConfirmed());
    }

    /**
     * Determine if the student already has a build in hand.
     *
     * One student, one project — the platform exists to bridge a student to a
     * client, not to stack work on whoever answers first. Being accepted onto
     * a posting that is not finished is what counts as taken; once it is
     * completed, closed or archived they are free to take the next one.
     *
     * The mirror of the client's one-posting cap in ProjectPolicy::create().
     */
    public function holdsProjectInHand(): bool
    {
        return $this->applications()
            ->where('status', ApplicationStatus::Accepted)
            ->whereHas('project', fn (Builder $query) => $query->withoutTrashed()->unfinished())
            ->exists();
    }

    /**
     * The students building alongside this one: their own team, minus them.
     *
     * A student leads exactly one team, so this is the group a client's build
     * is actually carried out by. Each row keeps its membership in `pivot`,
     * so a caller can show the job title the team gave them. Empty for a
     * student who works alone, and for a teammate — the build belongs to the
     * leader, and User::projectHolder() is how you get from one to the other.
     *
     * @return Collection<int, self>
     */
    public function teammates(): Collection
    {
        /*
         * The team this student is on, whoever owns it: a Project Manager
         * can hand the role on, and the builds this student signed stay
         * their whole team's work either way.
         */
        $team = $this->studentTeam();

        if ($team === null) {
            return new Collection;
        }

        return $team->members()
            ->where('users.id', '!=', $this->id)
            ->with('studentProfile')
            ->get();
    }

    /**
     * Determine if the student is tied to a build and may not take another.
     *
     * Holding one yourself (holdsProjectInHand) or being on the team of the
     * student who does. A teammate works on that same build, so they are spoken
     * for too until the client completes it: no applying, no accepting an
     * invitation, and no appearing on a client's Recruit list.
     */
    public function isLockedToProject(): bool
    {
        return static::query()->whereKey($this->id)->lockedToProject()->exists();
    }

    /**
     * Get the student whose build this student is tied to.
     *
     * Themselves when they hold it, otherwise the leader of the team they are
     * on. Null when they are free. The dashboard reads it, so a teammate sees
     * the project they are working on rather than an empty page.
     */
    public function projectHolder(): ?self
    {
        if ($this->holdsProjectInHand()) {
            return $this;
        }

        return static::query()
            ->whereIn('id', static::projectHolderIds())
            ->whereIn('id', Membership::query()
                ->select('user_id')
                ->whereIn('team_id', Membership::query()->select('team_id')->where('user_id', $this->id)))
            ->first();
    }

    /**
     * The one team a student is on: their own, or the one they joined.
     */
    public function studentTeam(): ?Team
    {
        return $this->teams()->orderBy('team_members.id')->first();
    }

    /**
     * Scope the query to students tied to a build, as isLockedToProject() means it.
     *
     * Written as subqueries so a list — the Recruit screen — can leave every
     * locked student out in one query instead of asking each row.
     *
     * @param  Builder<User>  $query
     */
    public function scopeLockedToProject(Builder $query): void
    {
        /* Any team with a member holding a build — whoever is its Project Manager now. */
        $holdingTeams = Membership::query()
            ->select('team_id')
            ->whereIn('user_id', static::projectHolderIds());

        $query->where(fn (Builder $inner) => $inner
            ->whereIn($query->qualifyColumn('id'), static::projectHolderIds())
            ->orWhereIn($query->qualifyColumn('id'), Membership::query()
                ->select('user_id')
                ->whereIn('team_id', $holdingTeams)));
    }

    /**
     * The ids of students accepted onto a posting that is not finished.
     *
     * @return Builder<Application>
     */
    protected static function projectHolderIds(): Builder
    {
        return Application::query()
            ->select('user_id')
            ->where('status', ApplicationStatus::Accepted)
            ->whereHas('project', fn (Builder $query) => $query->withoutTrashed()->unfinished());
    }

    /**
     * Scope the query to users with the given role.
     *
     * @param  Builder<User>  $query
     */
    public function scopeRole(Builder $query, UserRole $role): void
    {
        $query->where('role', $role);
    }
}
