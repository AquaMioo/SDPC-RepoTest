<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\FinishInvitedAccount;
use App\Enums\LegalDocument;
use App\Enums\OneTimePasswordPurpose;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\School;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Verification\OneTimePasswordService;
use App\Support\PendingGoogleRegistration;
use App\Support\PendingMicrosoftRegistration;
use App\Support\PendingRegistration;
use App\Support\PendingSchoolEmailRegistration;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Contracts\RegisterResponse;

/**
 * Client and student registration, behind an emailed code.
 *
 * This replaces Fortify's registration feature, which is switched off in
 * config/fortify.php so these route names are free. The reason for owning it
 * is the order of events: Fortify creates the account and signs the person in
 * on the same request, and there is no seam in that where an address can be
 * proved first.
 *
 * So nothing is created until the code comes back. The validated form waits in
 * the session (App\Support\PendingRegistration) and the User row is written by
 * the same CreateNewUser action Fortify would have called — one request later,
 * to an address somebody has demonstrably opened.
 *
 * The admin portal is untouched by all of this. Administrator accounts are
 * created by the developers and sign in through routes/admin.php, which never
 * reaches this controller.
 */
class RegistrationController extends Controller
{
    public function __construct(
        private readonly OneTimePasswordService $passwords,
        private readonly CreateNewUser $createUser,
        private readonly FinishInvitedAccount $finishAccount,
    ) {}

    /**
     * Show the sign up form.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            /*
             * The documents the terms checkbox agrees to, read in full in a
             * dialog before the box can be ticked.
             */
            'agreementDocuments' => collect([
                LegalDocument::TermsOfService,
                LegalDocument::UserAgreement,
                LegalDocument::PrivacyPolicy,
            ])->map(fn (LegalDocument $document): array => [
                'slug' => $document->value,
                'title' => $document->title(),
                /* The same saved copy the legal pages show. */
                ...$document->content(),
            ])->all(),
            'canLoginWithGoogle' => (bool) config('services.google.enabled'),
            'googleSetupHint' => $this->shouldHintAtGoogleSetup(),
            'canLoginWithMicrosoft' => (bool) config('services.microsoft.enabled'),
            'microsoftSetupHint' => $this->shouldHintAtMicrosoftSetup(),
            'roles' => UserRole::selfAssignable(),
            'teamInvitation' => $this->teamInvitation($request),
            // Set once someone has come back from Google without an account
            // yet: the form prefills from it and drops the password fields.
            'googleProfile' => PendingGoogleRegistration::get(),
            // The student counterpart: a school Microsoft account, which locks
            // the form to Student and fills in the school email.
            'microsoftProfile' => $this->microsoftProfile(),
            /*
             * The Student tab's own way to the same place: a school address
             * with a code on its way to it, and then the address once proved.
             * Once proved it behaves like the Microsoft identity above.
             */
            'schoolEmailCode' => $this->schoolEmailCode(),
            'schoolEmailProfile' => $this->schoolEmailProfile(),
            /*
             * The domains a school actually issues addresses on, so the field
             * can tick the moment a real one is typed instead of waiting for a
             * round trip per keystroke.
             *
             * Safe to publish: an email domain is on every business card the
             * school prints. And it is only an indicator — SchoolEmailVerifier
             * checks the same list server-side before a code is ever sent, so
             * editing this array in the browser buys nothing.
             */
            'schoolDomains' => School::query()
                ->whereNotNull('domain')
                ->pluck('domain')
                ->map(fn (string $domain): string => mb_strtolower($domain))
                ->values(),
        ]);
    }

    /**
     * Take the sign up and send a code to the address on it.
     *
     * A Google or Microsoft identity skips the code outright — the provider has
     * already proved the address, and asking somebody to check the inbox we
     * were just handed proof of is theatre.
     *
     * A student's code goes to their school address, which is the account's
     * address; a client's goes to the email they typed.
     */
    public function store(RegisterRequest $request): RedirectResponse
    {
        if (PendingMicrosoftRegistration::exists() || PendingSchoolEmailRegistration::exists()) {
            /*
             * The proved school address may belong to an account a teammate
             * made before its owner signed up (User::awaitsRegistration). That
             * account is completed — their name, their password — rather than
             * refused as taken, and keeps its team and role.
             */
            $unfinished = $this->unfinishedAccount();

            if ($unfinished !== null) {
                return $this->finishInvitedAccount($unfinished, [
                    ...$request->validated(),
                    'password_confirmation' => $request->input('password_confirmation'),
                ]);
            }

            try {
                /*
                 * A school-email student may choose a password on this step.
                 * validated() drops its confirmation, and CreateNewUser checks
                 * `confirmed` again, so it rides along — as it does below.
                 */
                return $this->completeRegistration([
                    ...$request->validated(),
                    'password_confirmation' => $request->input('password_confirmation'),
                ]);
            } catch (ValidationException $exception) {
                return $this->abandonRegistration($exception);
            }
        }

        if (PendingGoogleRegistration::exists()) {
            return $this->completeRegistration($request->validated());
        }

        $payload = $request->validated();

        /*
         * validated() drops password_confirmation, since it is not a rule key
         * of its own. CreateNewUser validates the payload again on the far
         * side of the code — it is the Fortify contract and does not assume it
         * was called from here — and its `confirmed` rule would fail without
         * it, so it rides along.
         */
        $payload['password_confirmation'] = $request->input('password_confirmation');

        $email = mb_strtolower(trim((string) ($payload['role'] === UserRole::Student->value
            ? $payload['school_email']
            : $payload['email'])));

        /*
         * A different address than last time means the earlier code is now
         * pointed at nobody, so it is dropped rather than left standing.
         */
        $previous = PendingRegistration::email();

        if ($previous !== null && $previous !== $email) {
            $this->passwords->forget($previous, OneTimePasswordPurpose::Registration);
        }

        PendingRegistration::put($payload, $email);

        /*
         * A false return means one went out moments ago and is still valid, so
         * there is nothing to do but show the screen it is typed into.
         */
        $this->passwords->send($email, OneTimePasswordPurpose::Registration);

        return to_route('register.verify');
    }

    /**
     * Open the sign up screen from a team invitation email (spec 2026-12-04).
     *
     * Add Teammates mails an address nobody has registered a signed link to
     * here. Opening it proves the address exactly as the Student tab's code
     * would — the signature exists only in that inbox — so the screen opens on
     * the rest of the form with the school email filled in and locked: the
     * student types their first and last name and a password. ?invitation
     * keeps the team's name on the screen throughout, and the invitation
     * itself (team and role) waits on their dashboard once the account exists.
     *
     * An address that already has a finished account goes to Log in with the
     * invitation instead; an expired, used or tampered link back to Sign Up
     * with a toast.
     */
    public function invitation(Request $request, TeamInvitation $invitation): RedirectResponse
    {
        if (! $request->hasValidRelativeSignature() || ! $invitation->isPending()) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => __('This invitation link has expired or has already been used. Ask your Project Manager to invite you again.'),
            ]);

            return to_route('register');
        }

        $email = mb_strtolower(trim($invitation->email));
        $account = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($account !== null && ! $account->awaitsRegistration()) {
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => __('You already have an SDPC account. Log in to accept the invitation.'),
            ]);

            return to_route('login', ['invitation' => $invitation->code]);
        }

        /* One sign up at a time, as on the Student tab (SchoolEmailCodeController::send). */
        $awaiting = PendingSchoolEmailRegistration::awaitingEmail();

        if ($awaiting !== null) {
            $this->passwords->forget($awaiting, OneTimePasswordPurpose::Registration);
        }

        PendingGoogleRegistration::forget();
        PendingMicrosoftRegistration::forget();
        PendingRegistration::forget();

        PendingSchoolEmailRegistration::markVerifiedFor($email);

        return to_route('register', ['invitation' => $invitation->code]);
    }

    /**
     * Show the screen the code is typed into.
     */
    public function verify(): Response|RedirectResponse
    {
        $pending = PendingRegistration::get();

        if ($pending === null) {
            return to_route('register');
        }

        return Inertia::render('auth/verify-otp', [
            'email' => $pending['email'],
            'codeLength' => (int) config('otp.length'),
            'expiresAfter' => (int) config('otp.expires_after'),
            'secondsUntilResend' => $this->passwords->secondsUntilResend(
                $pending['email'],
                OneTimePasswordPurpose::Registration,
            ),
        ]);
    }

    /**
     * Check the code and, if it holds, create the account.
     */
    public function confirm(Request $request): RedirectResponse
    {
        $pending = PendingRegistration::get();

        if ($pending === null) {
            return to_route('register');
        }

        $request->validate(['code' => ['required', 'string']]);

        $result = $this->passwords->check(
            $pending['email'],
            OneTimePasswordPurpose::Registration,
            (string) $request->input('code'),
        );

        if (! $result->isValid()) {
            throw ValidationException::withMessages(['code' => [$result->message()]]);
        }

        try {
            return $this->completeRegistration($pending['payload']);
        } catch (ValidationException $exception) {
            return $this->abandonRegistration($exception);
        }
    }

    /**
     * Give up on a sign up that cannot be completed, and say why.
     *
     * Only one thing realistically lands here: the address was claimed by
     * somebody else while the code was in the post, and CreateNewUser refuses
     * it. That is not recoverable by retyping the code — and the code has just
     * been spent proving the address, so staying on the verify screen would
     * leave the person entering fresh codes against an account that already
     * exists, reading an `email` error on a screen that only renders `code`.
     *
     * So the sign up is dropped and they are sent to sign in, where the
     * existing account is the answer. Anything else is rethrown rather than
     * swallowed.
     *
     * @throws ValidationException
     */
    private function abandonRegistration(ValidationException $exception): RedirectResponse
    {
        if (! array_key_exists('email', $exception->errors())) {
            throw $exception;
        }

        PendingRegistration::forget();
        PendingMicrosoftRegistration::forget();
        PendingSchoolEmailRegistration::forget();

        /*
         * Written here rather than forwarded from the exception. Whichever of
         * the two guards fired — the `unique` rule or CreateNewUser's own
         * check — the message underneath is a field error phrased for a form
         * this person is no longer looking at.
         */
        Inertia::flash('toast', [
            'type' => 'error',
            'message' => __('An account already exists for that address. Please sign in instead.'),
        ]);

        return to_route('login');
    }

    /**
     * Send another code, unless one went out moments ago.
     */
    public function resend(): RedirectResponse
    {
        $email = PendingRegistration::email();

        if ($email === null) {
            return to_route('register');
        }

        $sent = $this->passwords->send($email, OneTimePasswordPurpose::Registration);

        Inertia::flash('toast', $sent
            ? ['type' => 'success', 'message' => __('A new code is on its way.')]
            : ['type' => 'error', 'message' => __('A code was just sent. Give it a moment before asking for another.')],
        );

        return back();
    }

    /**
     * Abandon the sign up and go back to the form.
     *
     * Used by the "wrong address?" link. The code is dropped with it, so it
     * cannot be typed into a later attempt against the same address.
     */
    public function cancel(): RedirectResponse
    {
        $email = PendingRegistration::email();

        if ($email !== null) {
            $this->passwords->forget($email, OneTimePasswordPurpose::Registration);
        }

        PendingRegistration::forget();

        return to_route('register');
    }

    /**
     * Drop a Google, Microsoft or school-email identity and start again.
     *
     * The identity locks both the role and the address, so without this
     * somebody who pressed the wrong button — or typed their school address
     * wrong — would be stuck with it until the session expired. A code still
     * on its way is dropped with it, so it cannot finish a later attempt.
     */
    public function forgetIdentity(): RedirectResponse
    {
        $awaiting = PendingSchoolEmailRegistration::awaitingEmail();

        if ($awaiting !== null) {
            $this->passwords->forget($awaiting, OneTimePasswordPurpose::Registration);
        }

        PendingGoogleRegistration::forget();
        PendingMicrosoftRegistration::forget();
        PendingSchoolEmailRegistration::forget();

        return to_route('register');
    }

    /**
     * Create the account, sign them in, and send them where they belong.
     *
     * The response is Fortify's own, so the team-scoped redirect and the
     * administrator's separate landing page keep working exactly as they did.
     *
     * @param  array<string, mixed>  $payload
     */
    private function completeRegistration(array $payload): RedirectResponse
    {
        $user = $this->createUser->create($payload);

        PendingRegistration::forget();

        event(new Registered($user));

        Auth::login($user);

        request()->session()->regenerate();

        $response = app(RegisterResponse::class)->toResponse(request());

        return $response instanceof RedirectResponse
            ? $response
            : redirect()->intended((string) config('fortify.home'));
    }

    /**
     * Complete an account a teammate made, sign its owner in, and send them on.
     *
     * Signed in through the same response as a new sign up, so they land where
     * any student does (their profile first, then the dashboard, where any
     * invitation waiting on the address is offered).
     *
     * @param  array<string, mixed>  $payload
     */
    private function finishInvitedAccount(User $account, array $payload): RedirectResponse
    {
        $user = $this->finishAccount->handle($account, $payload);

        PendingRegistration::forget();

        Auth::login($user);

        request()->session()->regenerate();

        $response = app(RegisterResponse::class)->toResponse(request());

        return $response instanceof RedirectResponse
            ? $response
            : redirect()->intended((string) config('fortify.home'));
    }

    /**
     * The unfinished account (User::awaitsRegistration) behind the proved school address, if any.
     */
    private function unfinishedAccount(): ?User
    {
        $email = PendingSchoolEmailRegistration::verifiedEmail();

        if ($email === null) {
            return null;
        }

        $account = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();

        return $account?->awaitsRegistration() ? $account : null;
    }

    /**
     * Get the pending team invitation context for the sign up screen.
     *
     * @return array{code: string, teamName: string}|null
     */
    private function teamInvitation(Request $request): ?array
    {
        $invitationCode = $request->query('invitation');

        if (! is_string($invitationCode)) {
            return null;
        }

        $invitation = TeamInvitation::query()
            ->with('team')
            ->where('code', $invitationCode)
            ->whereNull('accepted_at')
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()))
            ->first();

        if (! $invitation) {
            return null;
        }

        return [
            'code' => $invitation->code,
            'teamName' => $invitation->team->name,
        ];
    }

    /**
     * Get the school Microsoft identity waiting to become an account.
     *
     * The Microsoft id stays on the server: the form only needs what it shows.
     *
     * @return array{email: string, first_name: string, last_name: string}|null
     */
    private function microsoftProfile(): ?array
    {
        $pending = PendingMicrosoftRegistration::get();

        return $pending === null ? null : [
            'email' => $pending['email'],
            'first_name' => $pending['first_name'],
            'last_name' => $pending['last_name'],
        ];
    }

    /**
     * Get the school address the student has proved with a code.
     *
     * @return array{email: string}|null
     */
    private function schoolEmailProfile(): ?array
    {
        $email = PendingSchoolEmailRegistration::verifiedEmail();

        return $email === null ? null : ['email' => $email];
    }

    /**
     * Get the school address a code is waiting on, for the Student tab's code box.
     *
     * @return array{email: string, codeLength: int, expiresAfter: int, secondsUntilResend: int}|null
     */
    private function schoolEmailCode(): ?array
    {
        $email = PendingSchoolEmailRegistration::awaitingEmail();

        return $email === null ? null : [
            'email' => $email,
            'codeLength' => (int) config('otp.length'),
            'expiresAfter' => (int) config('otp.expires_after'),
            'secondsUntilResend' => $this->passwords->secondsUntilResend($email, OneTimePasswordPurpose::Registration),
        ];
    }

    /**
     * Determine if the sign up screen should explain why Microsoft is missing.
     *
     * Only ever true outside production, like the Google hint.
     */
    private function shouldHintAtMicrosoftSetup(): bool
    {
        return ! config('services.microsoft.enabled') && ! app()->isProduction();
    }

    /**
     * Determine if the sign up screen should explain why Google is missing.
     *
     * Only ever true outside production: end users should simply not see the
     * button, while a developer gets told what is unset.
     */
    private function shouldHintAtGoogleSetup(): bool
    {
        return ! config('services.google.enabled') && ! app()->isProduction();
    }
}
