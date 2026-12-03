<?php

namespace App\Http\Controllers\Messaging;

use App\Actions\Messaging\AnnounceMeeting;
use App\Actions\Messaging\RingParticipants;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Messaging\OpenMeetingRequest;
use App\Http\Requests\Messaging\RescheduleMeetingRequest;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Messaging\MeetingCancelled;
use App\Notifications\Messaging\MeetingRescheduled;
use App\Services\Agora\RtcTokenBuilder;
use App\Support\MeetingScheduling;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

/**
 * Video meetings on a project conversation.
 *
 * Every method gates on the conversation's own participant check, the same one
 * ConversationController and App\Broadcasting\ConversationChannel use. A call
 * is another door into the thread, so it answers to the same rule — Agora
 * itself has no idea who belongs in a channel, and a token is the only thing
 * standing between a channel name and anybody who has it.
 *
 * The module is absent rather than half-built when config('agora.enabled') is
 * false: the routes 404, so nothing offers a call the platform cannot place.
 */
class MeetingController extends Controller
{
    public function __construct(
        private readonly AnnounceMeeting $announce,
        private readonly RingParticipants $ring,
    ) {}

    /**
     * Open a meeting on a thread, now or for later.
     *
     * One endpoint for both because they create the same row — the only
     * difference is whether anybody is in it yet. A call started now comes
     * back with a token because the caller is about to join it; a meeting
     * booked for later does not, because there is nothing to join and a token
     * minted now would have expired by the time there was.
     *
     * Pressing Call while somebody is already in a call on the thread joins
     * that call. In a group thread two people pressing Call used to open two
     * separate calls, and the group split between them without knowing.
     */
    public function store(OpenMeetingRequest $request, Team $currentTeam, Conversation $conversation): JsonResponse
    {
        $this->ensureEnabled();

        $user = $request->user();

        abort_unless($conversation->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);

        /* A call is chatting too: it waits until both sides have accepted each other. */
        abort_unless($conversation->isOpenForChat(), HttpResponse::HTTP_FORBIDDEN);

        $scheduledAt = $this->onAppClock($request->date('scheduled_at'));

        /** @var array{0: Meeting, 1: bool} $opened */
        $opened = DB::transaction(function () use ($conversation, $user, $scheduledAt): array {
            if ($scheduledAt === null) {
                /*
                 * Locked on the thread, so two people pressing Call at the
                 * same moment end up in one call rather than one each.
                 */
                Conversation::query()->whereKey($conversation->id)->lockForUpdate()->first();

                $running = $conversation->meetings()->inProgress()->first();

                if ($running !== null) {
                    $running->markPresent($user);

                    return [$running, false];
                }
            } else {
                /*
                 * One active scheduled meeting per project conversation,
                 * whoever in it booked it (spec 2026-12-04). Asked under a
                 * lock on the conversation, so two members booking at the
                 * same moment cannot both get it; other conversations are
                 * never counted.
                 */
                $refusal = MeetingScheduling::refusal($conversation);

                if ($refusal !== null) {
                    throw ValidationException::withMessages(['scheduled_at' => $refusal]);
                }
            }

            $meeting = $conversation->meetings()->create([
                'created_by' => $user->id,
                'channel_name' => Meeting::newChannelName(),
                'scheduled_at' => $scheduledAt,
                'started_at' => $scheduledAt === null ? now() : null,
            ]);

            if (! $meeting->isScheduled()) {
                $meeting->markPresent($user);
            }

            return [$meeting, true];
        });

        [$meeting, $isNew] = $opened;

        /* Joining a call already ringing rings nobody a second time. */
        if (! $isNew) {
            return response()->json($this->joinPayload($meeting, $user->id));
        }

        /*
         * A courtesy on top of a write that already succeeded, exactly as
         * AnnounceMessage treats MessageSent: the invitation failing to reach
         * the other side must never fail the call for the person placing it.
         */
        $this->announce->handle($meeting);

        /*
         * A call started now rings everyone else in the thread, wherever they
         * are on the platform. A booked meeting is a diary entry, not a ring.
         */
        if (! $meeting->isScheduled()) {
            $this->ring->ring($meeting, $user);
        }

        if ($meeting->isScheduled()) {
            return response()->json([
                'meeting' => $this->present($meeting),
                'token' => null,
            ], HttpResponse::HTTP_CREATED);
        }

        return response()->json(
            $this->joinPayload($meeting, $user->id),
            HttpResponse::HTTP_CREATED,
        );
    }

    /**
     * The call in a window of its own.
     *
     * Messenger opens this in a separate browser window when a call starts or
     * is joined, so the chat stays usable beside it. The page joins through
     * token() like the in-page screen did — the participant check runs there
     * again — and closes itself when its person leaves or the call ends.
     */
    public function window(Request $request, Team $currentTeam, Meeting $meeting): InertiaResponse
    {
        $this->ensureEnabled();

        $user = $request->user();

        abort_unless($meeting->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);

        $conversation = $meeting->conversation()
            ->with(['project.team.clientProfile', 'student', 'members'])
            ->firstOrFail();

        /*
         * The other side, the way the thread names them for this reader: a
         * client sees the student, the student side sees the business.
         */
        $participant = $conversation->sideFor($user) === UserRole::Client
            ? ($conversation->student?->name ?? __('The student'))
            : ($conversation->project->team->clientProfile?->business_name ?? $conversation->project->team->name);

        return Inertia::render('messaging/call', [
            'meetingId' => $meeting->id,
            'title' => $conversation->project->title,
            'participant' => $participant,
            /* Gone already: the window says so and closes instead of joining. */
            'joinable' => $meeting->isJoinable(),
        ]);
    }

    /**
     * Issue a token for joining a meeting already open.
     *
     * Separate from store() because the other side joins a call they did not
     * create, and because a token expires while a meeting may outlive it.
     */
    public function token(Request $request, Team $currentTeam, Meeting $meeting): JsonResponse
    {
        $this->ensureEnabled();

        $user = $request->user();

        abort_unless($meeting->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);
        abort_unless($meeting->isJoinable(), HttpResponse::HTTP_GONE);

        /*
         * Joining a booked meeting is what starts it. Recorded here rather
         * than on a schedule, because a meeting nobody turned up to should not
         * read as one that ran — started_at means somebody was there.
         */
        if ($meeting->started_at === null) {
            $meeting->forceFill(['started_at' => now()])->save();
        }

        $meeting->markPresent($user);

        return response()->json($this->joinPayload($meeting->fresh(), $user->id));
    }

    /**
     * Still here.
     *
     * The call screen calls this every 20 seconds. A tab that is closed, or a
     * connection that drops, never says goodbye; the heartbeat stopping is
     * how the platform finds out, so a call nobody is left in stops being
     * offered to join.
     *
     * 410 once the call is over, which tells the screen to close.
     */
    public function heartbeat(Request $request, Team $currentTeam, Meeting $meeting): HttpResponse
    {
        $this->ensureEnabled();

        $user = $request->user();

        abort_unless($meeting->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);
        abort_unless($meeting->isJoinable(), HttpResponse::HTTP_GONE);

        $meeting->markPresent($user);

        return response()->noContent();
    }

    /**
     * Leave a call, leaving it running for everyone still in it.
     *
     * The call ends only when the last person leaves — and then whoever is
     * still being rung for it stops ringing, which is also what happens when
     * a caller gives up before anybody answers.
     */
    public function leave(Request $request, Team $currentTeam, Meeting $meeting): JsonResponse
    {
        $this->ensureEnabled();

        $user = $request->user();

        abort_unless($meeting->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);

        if ($meeting->markLeft($user)) {
            $this->ring->hangUp($meeting, $user);
        }

        return response()->json(['meeting' => $this->present($meeting->fresh())]);
    }

    /**
     * Move a booked call to a new time. Any participant may, as with end().
     *
     * The same row is updated rather than a second one booked, so the old
     * time stops being the meeting's schedule everywhere it is read (the
     * thread, the dashboards' upcoming meetings) and nobody turns up to it.
     * Only a call nobody has joined yet: once it has started, or ended, there
     * is no booking left to move. Everyone else in the thread is told — live
     * over the thread's channel (MeetingScheduled, the same event a booking
     * sends) and in the bell (MeetingRescheduled).
     */
    public function reschedule(RescheduleMeetingRequest $request, Team $currentTeam, Meeting $meeting): JsonResponse
    {
        $this->ensureEnabled();

        $user = $request->user();

        abort_unless($meeting->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);

        /* A thread nobody may write in — not accepted yet, or archived — books nothing either. */
        abort_unless($meeting->conversation->isOpenForChat(), HttpResponse::HTTP_FORBIDDEN);

        $previousAt = DB::transaction(function () use ($meeting, $request): ?CarbonInterface {
            $locked = Meeting::query()->lockForUpdate()->findOrFail($meeting->id);

            if (! $locked->isScheduled() || $locked->ended_at !== null) {
                throw ValidationException::withMessages([
                    'scheduled_at' => __('This call has already started or ended, so it cannot be rescheduled.'),
                ]);
            }

            $previousAt = $locked->scheduled_at;

            $locked->forceFill(['scheduled_at' => $this->onAppClock($request->date('scheduled_at'))])->save();

            return $previousAt;
        });

        $meeting->refresh()->load('conversation.project');

        /* Courtesies on top of a write that already succeeded, like a booking's. */
        $this->announce->handle($meeting);
        $this->notifyOthers($meeting, $user, $previousAt);

        return response()->json(['meeting' => $this->present($meeting)]);
    }

    /**
     * Call off a booked call (spec 2026-12-03).
     *
     * Any participant may, the same people who may reschedule it. Only a call
     * nobody has joined yet: once it started, or ended, or was already called
     * off, there is no booking left to cancel. The row is kept, marked
     * cancelled (and ended, so it is never offered to join again), and leaves
     * the thread's list. Everyone else in the conversation sees a three-second
     * notice in the thread (App\Events\MeetingCancelled) and a row in their
     * bell (App\Notifications\Messaging\MeetingCancelled).
     */
    public function cancel(Request $request, Team $currentTeam, Meeting $meeting): JsonResponse
    {
        $this->ensureEnabled();

        $user = $request->user();

        abort_unless($meeting->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);

        DB::transaction(function () use ($meeting, $user): void {
            $locked = Meeting::query()->lockForUpdate()->findOrFail($meeting->id);

            if (! $locked->isScheduled() || $locked->ended_at !== null) {
                throw ValidationException::withMessages([
                    'meeting' => $locked->isCancelled()
                        ? __('This call was already cancelled.')
                        : __('This call has already started or ended, so it cannot be cancelled.'),
                ]);
            }

            $locked->forceFill([
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'ended_at' => now(),
            ])->save();
        });

        $meeting->refresh()->load(['conversation.project', 'canceller']);

        /*
         * Courtesies on top of a write that already succeeded. The thread's
         * own channel shows the cancellation as a notice for three seconds
         * and drops the call from its list (MeetingCancelled); nothing is
         * written to the conversation's messages.
         */
        $this->announce->handle($meeting);

        try {
            Notification::send(
                $meeting->conversation->participants()->reject(fn (User $person): bool => $person->is($user))->values(),
                new MeetingCancelled($meeting, $user),
            );
        } catch (Throwable $exception) {
            Log::warning('A meeting was cancelled but the other participants could not be notified.', [
                'meeting_id' => $meeting->id,
                'reason' => $exception->getMessage(),
            ]);
        }

        return response()->json(['meeting' => $this->present($meeting)]);
    }

    /**
     * Put the moved call in everyone else's bell; a failed note never undoes the move.
     */
    private function notifyOthers(Meeting $meeting, User $movedBy, ?CarbonInterface $previousAt): void
    {
        try {
            Notification::send(
                $meeting->conversation->participants()->reject(fn (User $person): bool => $person->is($movedBy))->values(),
                new MeetingRescheduled($meeting, $movedBy, $previousAt),
            );
        } catch (Throwable $exception) {
            Log::warning('A meeting was rescheduled but the other participants could not be notified.', [
                'meeting_id' => $meeting->id,
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Close a meeting for everyone. Any participant may.
     */
    public function end(Request $request, Team $currentTeam, Meeting $meeting): JsonResponse
    {
        $this->ensureEnabled();

        abort_unless($meeting->isParticipant($request->user()), HttpResponse::HTTP_FORBIDDEN);

        /* Idempotent: two people hanging up together is the normal case. */
        if ($meeting->ended_at === null) {
            $meeting->forceFill(['ended_at' => now()])->save();

            /* Whoever is still being rung for it should stop ringing. */
            $this->ring->hangUp($meeting, $request->user());
        }

        return response()->json(['meeting' => $this->present($meeting->fresh())]);
    }

    /**
     * What somebody joining a call needs: the call, their token, and who else
     * might turn up in it.
     *
     * `people` names the tiles. Agora only knows each person by uid (the user
     * id), and everyone listed can already read every name in the thread.
     *
     * @return array{meeting: array<string, mixed>, token: array<string, mixed>, people: list<array{uid: int, name: string}>}
     */
    private function joinPayload(Meeting $meeting, int $uid): array
    {
        return [
            'meeting' => $this->present($meeting),
            'token' => $this->tokenFor($meeting, $uid),
            'people' => $meeting->conversation
                ->participants()
                ->map(fn (User $person): array => ['uid' => $person->id, 'name' => $person->name])
                ->values()
                ->all(),
        ];
    }

    /**
     * Mint a channel-scoped, user-scoped token.
     */
    private function tokenFor(Meeting $meeting, int $uid): array
    {
        $builder = new RtcTokenBuilder(
            (string) config('agora.app_id'),
            (string) config('agora.app_certificate'),
        );

        $ttl = (int) config('agora.token_ttl');

        return [
            'appId' => (string) config('agora.app_id'),
            'channel' => $meeting->channel_name,
            'uid' => $uid,
            'token' => $builder->build($meeting->channel_name, $uid, $ttl),
            'expiresIn' => $ttl,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Meeting $meeting): array
    {
        return [
            'id' => $meeting->id,
            'conversationId' => $meeting->conversation_id,
            'channel' => $meeting->channel_name,
            'createdBy' => $meeting->created_by,
            'scheduledAt' => $meeting->scheduled_at?->toIso8601String(),
            'isScheduled' => $meeting->isScheduled(),
            'startedAt' => $meeting->started_at?->toIso8601String(),
            'endedAt' => $meeting->ended_at?->toIso8601String(),
            'cancelledAt' => $meeting->cancelled_at?->toIso8601String(),
        ];
    }

    /**
     * A booked time moved onto the application's clock before it is saved.
     *
     * The browser sends the moment in UTC ("...Z"). Eloquent writes a date as
     * the wall-clock time of whatever zone it carries, and the MySQL session
     * reads that as +08:00 (.ai/rules/config.md) — so a UTC moment was stored
     * eight hours early, and a call booked for later today vanished from the
     * thread as already past (owner, 2026-12-03). The same instant on
     * Singapore Time is stored exactly.
     */
    private function onAppClock(?CarbonInterface $at): ?CarbonInterface
    {
        return $at?->setTimezone((string) config('app.timezone'));
    }

    /**
     * Without credentials there is no call to place, so the routes are absent.
     */
    private function ensureEnabled(): void
    {
        abort_unless(
            (bool) config('agora.enabled')
                && filled(config('agora.app_id'))
                && filled(config('agora.app_certificate')),
            HttpResponse::HTTP_NOT_FOUND,
        );
    }
}
