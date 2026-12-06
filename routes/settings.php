<?php

use App\Http\Controllers\Settings\AccountDeletionCodeController;
use App\Http\Controllers\Settings\AppealController;
use App\Http\Controllers\Settings\GcashAccountController;
use App\Http\Controllers\Settings\PasswordSetupController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Teams\RepresentativeAppealController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamMemberController;
use App\Http\Middleware\EnsureStudentCanManageTeam;
use App\Http\Middleware\EnsureTeamMembership;
use App\Http\Middleware\RequirePasswordUnlessFirstPassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');

    /*
     * Account Information → Review Appeal. Deliberately in the `auth`-only
     * group, with no verification or monitoring gate on it: an account under
     * review must be able to answer the review, and gating the appeal behind
     * the state being appealed would close the only door out of it.
     */
    Route::post('settings/appeal', [AppealController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('profile.appeal.store');

    /*
     * A first password for an account signed up without one (a student's
     * school-email code). A mailed code stands in for the current password
     * there is none of; see PasswordSetupController.
     */
    Route::post('settings/password/code', [PasswordSetupController::class, 'sendCode'])
        ->middleware('throttle:6,1')
        ->name('password-setup.code');
    Route::post('settings/password', [PasswordSetupController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('password-setup.store');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    /*
     * Deleting an account that has no password to confirm with: a mailed code
     * stands in for it. See AccountDeletionCodeController.
     */
    Route::post('settings/profile/delete-code', AccountDeletionCodeController::class)
        ->middleware('throttle:6,1')
        ->name('profile.destroy.code');

    /*
     * Billing & Payment: the GCash account a client or student registers once
     * for the Project Extension Addendum. Private and always shown masked; see
     * GcashAccountController.
     */
    Route::get('settings/billing', [GcashAccountController::class, 'edit'])
        ->name('billing.edit');
    Route::put('settings/gcash', [GcashAccountController::class, 'update'])
        ->middleware('throttle:12,1')
        ->name('gcash.update');
    Route::delete('settings/gcash', [GcashAccountController::class, 'destroy'])
        ->name('gcash.destroy');

    /* A Google client with no password yet skips the confirm screen it could never pass. */
    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePasswordUnlessFirstPassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    /*
     * Team management is closed to Tier II students, who work as independent
     * developers (spec 2026-12-06): a page visit goes to their dashboard with
     * the reason, anything else is a 403. Their team record stays, so
     * {current_team} routing keeps working everywhere else.
     */
    Route::middleware(EnsureStudentCanManageTeam::class)->group(function () {
        Route::get('settings/teams', [TeamController::class, 'index'])->name('teams.index');
        Route::post('settings/teams', [TeamController::class, 'store'])->name('teams.store');
    });

    Route::middleware(EnsureTeamMembership::class)->group(function () {
        Route::middleware(EnsureStudentCanManageTeam::class)->group(function () {
            Route::get('settings/teams/{team}', [TeamController::class, 'edit'])->name('teams.edit');
            Route::patch('settings/teams/{team}', [TeamController::class, 'update'])->name('teams.update');
            /* A Tier I team's Group Description, written by its Project Manager (spec 2026-12-06). */
            Route::patch('settings/teams/{team}/description', [TeamController::class, 'updateDescription'])->name('teams.description.update');
            Route::delete('settings/teams/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');
            Route::post('settings/teams/{team}/switch', [TeamController::class, 'switch'])->name('teams.switch');
            Route::delete('settings/teams/{team}/leave', [TeamController::class, 'leave'])->name('teams.leave');

            Route::post('settings/teams/{team}/members', [TeamMemberController::class, 'batchStore'])->name('teams.members.batch');
            /* Add Teammates' "Username or Email" suggestions (LookUpStudents). */
            Route::get('settings/teams/{team}/members/suggestions', [TeamMemberController::class, 'suggestions'])
                ->middleware('throttle:60,1')
                ->name('teams.members.suggestions');
            Route::post('settings/teams/{team}/manager', [TeamMemberController::class, 'transferManager'])->name('teams.manager.transfer');
            Route::patch('settings/teams/{team}/members/{user}', [TeamMemberController::class, 'update'])->name('teams.members.update');
            Route::delete('settings/teams/{team}/members/{user}', [TeamMemberController::class, 'destroy'])->name('teams.members.destroy');
            /* The "no" on a removal vote; destroy is the "yes". */
            Route::post('settings/teams/{team}/members/{user}/keep', [TeamMemberController::class, 'keep'])->name('teams.members.keep');

            Route::post('settings/teams/{team}/invitations', [TeamInvitationController::class, 'store'])->name('teams.invitations.store');
            Route::delete('settings/teams/{team}/invitations/{invitation}', [TeamInvitationController::class, 'destroy'])->name('teams.invitations.destroy');
        });

        /* A remaining member asks the client to replace the team's representative on a project. */
        Route::post('settings/teams/{team}/representative-appeals', [RepresentativeAppealController::class, 'store'])
            ->middleware('throttle:12,1')
            ->name('teams.representative-appeals.store');
    });

    /* The client's answer, from their Team page (AgreementPolicy::decideRepresentativeAppeal). */
    Route::post('settings/representative-appeals/{representativeAppeal}/approve', [RepresentativeAppealController::class, 'approve'])
        ->name('representative-appeals.approve');
    Route::post('settings/representative-appeals/{representativeAppeal}/reject', [RepresentativeAppealController::class, 'reject'])
        ->name('representative-appeals.reject');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
