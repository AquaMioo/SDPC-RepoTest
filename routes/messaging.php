<?php

use App\Http\Controllers\Messaging\ConversationController;
use App\Http\Controllers\Messaging\ConversationMemberController;
use App\Http\Controllers\Messaging\MeetingController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

/*
 * Messaging.
 *
 * The one part of the platform both modules share, so it carries no role
 * middleware: a thread's own participant check is the gate, and it already
 * knows a client from a student.
 */
Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->group(function () {
        Route::get('messages', [ConversationController::class, 'index'])->name('messages.index');
        Route::post('messages', [ConversationController::class, 'store'])->name('messages.store');
        Route::get('messages/{conversation}', [ConversationController::class, 'index'])->name('messages.show');
        Route::post('messages/{conversation}', [ConversationController::class, 'send'])->name('messages.send');

        /*
         * Who is in a thread's group chat. The team's creator invites
         * teammates one by one and can take them out again. Declared before
         * the {message} routes below so the literal is not read as a message
         * id.
         */
        Route::post('messages/{conversation}/members', [ConversationMemberController::class, 'store'])->name('messages.members.store');
        Route::delete('messages/{conversation}/members/{member}', [ConversationMemberController::class, 'destroy'])->name('messages.members.destroy');

        /*
         * Acting on one message. Editing and removing belong to its sender;
         * reacting is open to either side. All three check the message belongs
         * to the thread named in the URL, so an id borrowed from another
         * conversation 404s rather than resolving.
         */
        Route::patch('messages/{conversation}/{message}', [ConversationController::class, 'edit'])->name('messages.edit');
        Route::delete('messages/{conversation}/{message}', [ConversationController::class, 'remove'])->name('messages.remove');
        Route::post('messages/{conversation}/{message}/reactions', [ConversationController::class, 'react'])->name('messages.react');

        /*
         * "Remove for you", beside messages.remove's "remove for everyone".
         * A hide is the viewer's own business, so this is open to either side
         * of the thread and to anybody's message, not just your own.
         */
        Route::post('messages/{conversation}/{message}/hide', [ConversationController::class, 'hide'])->name('messages.hide');

        /*
         * An attachment is read through the thread, never off the disk.
         *
         * The file lives on the public disk because that is where the volume
         * is mounted, but the disk is no longer published wholesale — see
         * config/filesystems.php. This is the only way to it, and it runs the
         * same participant check as the thread it belongs to.
         */
        Route::get('messages/{conversation}/{message}/image', [ConversationController::class, 'image'])->name('messages.image');

        /*
         * Video meetings, on the same thread and behind the same participant
         * check. They 404 while config('agora.enabled') is false, so the
         * module is absent rather than offering a call that cannot be placed.
         *
         * The token is a separate call from starting the meeting because the
         * other side joins a call it did not create, and because a token
         * expires while the meeting it names may outlive it.
         *
         * heartbeat and leave track who is still in a call, so a group call
         * keeps running when one person leaves and ends when the last does.
         */
        Route::post('messages/{conversation}/meetings', [MeetingController::class, 'store'])->name('meetings.store');
        Route::get('meetings/{meeting}/call', [MeetingController::class, 'window'])->name('meetings.window');
        Route::post('meetings/{meeting}/token', [MeetingController::class, 'token'])->name('meetings.token');
        Route::post('meetings/{meeting}/heartbeat', [MeetingController::class, 'heartbeat'])->name('meetings.heartbeat');
        Route::patch('meetings/{meeting}/leave', [MeetingController::class, 'leave'])->name('meetings.leave');
        Route::patch('meetings/{meeting}/end', [MeetingController::class, 'end'])->name('meetings.end');
        Route::patch('meetings/{meeting}/reschedule', [MeetingController::class, 'reschedule'])->name('meetings.reschedule');
        Route::patch('meetings/{meeting}/cancel', [MeetingController::class, 'cancel'])->name('meetings.cancel');
    });
