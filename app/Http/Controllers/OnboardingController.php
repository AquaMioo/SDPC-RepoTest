<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The first-login walkthrough (owner, 2026-10-18) calls this when it is
 * finished or skipped, so it never shows again for the account.
 */
class OnboardingController extends Controller
{
    /**
     * Mark the walkthrough done.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        $user->forceFill(['has_completed_onboarding' => true])->save();

        /*
         * A student still has to fill in their Description and skills before
         * the rest of the platform opens (spec 2026-12-03), so the walkthrough
         * ends on their profile, which says exactly what is missing.
         */
        if ($user->mustCompleteProfile() && $user->currentTeam !== null) {
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => __('One last step: add your Description and at least one skill to unlock SDPC.'),
                'id' => 'complete-profile',
            ]);

            return to_route('student.profile.edit', ['current_team' => $user->currentTeam->slug]);
        }

        return back();
    }
}
