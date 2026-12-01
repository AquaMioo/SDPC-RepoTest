<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\DecideRepresentativeAppeal;
use App\Actions\Teams\FileRepresentativeAppeal;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\FileRepresentativeAppealRequest;
use App\Models\Agreement;
use App\Models\RepresentativeAppeal;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Appeals to replace a student team's representative (spec 2026-12-02).
 *
 * The team files from its Team page; the client approves or rejects from
 * theirs. Every rule lives in the two actions, which say why they refuse.
 */
class RepresentativeAppealController extends Controller
{
    /**
     * File an appeal for one of the team's ongoing projects.
     */
    public function store(FileRepresentativeAppealRequest $request, Team $team, FileRepresentativeAppeal $fileAppeal): RedirectResponse
    {
        $agreement = Agreement::query()->findOrFail($request->integer('agreement_id'));

        $fileAppeal->handle($agreement, $request->user(), $request->validated('reason'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your appeal was sent to the client. Nothing changes until they approve it.')]);

        return back();
    }

    /**
     * Approve the appeal: the replacement takes over as representative.
     */
    public function approve(Request $request, RepresentativeAppeal $representativeAppeal, DecideRepresentativeAppeal $decide): RedirectResponse
    {
        Gate::authorize('decideRepresentativeAppeal', $representativeAppeal->agreement);

        try {
            $replacement = $decide->approve($representativeAppeal, $request->user());
        } catch (ValidationException $refused) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $refused->validator->errors()->first()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name now represents the team.', ['name' => $replacement->name])]);

        return back();
    }

    /**
     * Reject the appeal: the representative stays.
     */
    public function reject(Request $request, RepresentativeAppeal $representativeAppeal, DecideRepresentativeAppeal $decide): RedirectResponse
    {
        Gate::authorize('decideRepresentativeAppeal', $representativeAppeal->agreement);

        try {
            $decide->reject($representativeAppeal, $request->user());
        } catch (ValidationException $refused) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $refused->validator->errors()->first()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Appeal rejected. The representative stays as they are.')]);

        return back();
    }
}
