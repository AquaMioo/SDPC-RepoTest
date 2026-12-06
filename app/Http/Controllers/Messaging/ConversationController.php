<?php

namespace App\Http\Controllers\Messaging;

use App\Actions\Messaging\AnnounceMessage;
use App\Actions\Messaging\AnnounceUnreadChange;
use App\Actions\Messaging\NotifyOfMessage;
use App\Enums\MilestoneStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Messaging\EditMessageRequest;
use App\Http\Requests\Messaging\ReactToMessageRequest;
use App\Http\Requests\Messaging\SendMessageRequest;
use App\Models\AgreementMilestone;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\MeetingAttendee;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Support\MeetingScheduling;
use App\Support\StudentTier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Messaging, shared by both modules.
 *
 * A thread belongs to a posting and a student, and only exists where an
 * application already links the two. That single rule is the whole
 * authorisation model: there is no way to open a conversation with someone you
 * have no dealings with.
 */
class ConversationController extends Controller
{
    public function __construct(
        private readonly AnnounceMessage $announce,
        private readonly NotifyOfMessage $notify,
        private readonly AnnounceUnreadChange $unread,
    ) {}

    /**
     * Serve one message's picture, to somebody entitled to read the thread.
     *
     * Storage::disk('public')->url() handed out a plain static path, and the
     * web server answered it with no session and no check — a picture sent
     * inside a private conversation was readable by anybody holding the URL,
     * signed out. This is the same file behind the same gate as the words
     * around it.
     */
    public function image(
        Request $request,
        Team $currentTeam,
        Conversation $conversation,
        Message $message,
    ): StreamedResponse {
        $user = $request->user();

        abort_unless($conversation->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);

        // A message id from another thread must not resolve here.
        abort_unless($message->conversation_id === $conversation->id, HttpResponse::HTTP_NOT_FOUND);

        abort_if($message->attachment_path === null, HttpResponse::HTTP_NOT_FOUND);
        abort_if($message->isRemoved(), HttpResponse::HTTP_NOT_FOUND);

        $disk = Storage::disk('public');

        abort_unless($disk->exists($message->attachment_path), HttpResponse::HTTP_NOT_FOUND);

        /*
         * private, and no store: this is somebody's conversation, and a shared
         * cache holding it would undo the check above for the next reader.
         */
        return $disk->response($message->attachment_path, null, [
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    /**
     * The state of the work this thread is about.
     *
     * Null when there is no agreement yet: two people can be talking well
     * before anything is signed, and an empty progress ring beside that
     * conversation would be reporting on something that does not exist.
     *
     * @return array<string, mixed>|null
     */
    protected function intel(Conversation $conversation): ?array
    {
        $agreement = $conversation->project->agreements()
            ->with('milestones')
            ->latest('id')
            ->first();

        if ($agreement === null || $agreement->milestones->isEmpty()) {
            return null;
        }

        /* The one being worked on: the first the client has not accepted. */
        $current = $agreement->milestones
            ->sortBy('position')
            ->firstWhere(fn (AgreementMilestone $milestone): bool => $milestone->status !== MilestoneStatus::Approved);

        $open = $agreement->milestones
            ->filter(fn (AgreementMilestone $milestone): bool => $milestone->status !== MilestoneStatus::Approved)
            ->count();

        return [
            'title' => $current?->title,
            'progress' => $agreement->progress(),
            'due' => $current?->ends_on?->format('j M'),
            'open' => $open,
            'reference' => $agreement->reference,
        ];
    }

    /**
     * Show the inbox, with one thread open.
     */
    public function index(Request $request, Team $currentTeam, ?Conversation $conversation = null): Response|RedirectResponse
    {
        $user = $request->user();

        /*
         * visibleTo rather than forParticipant: a signed agreement closes the
         * pairing off, and the threads either side opened while shopping
         * around drop out of the inbox until it is finished. Nothing is
         * deleted — see Conversation::visibleTo().
         */
        $threads = Conversation::query()
            ->visibleTo($user)
            // members: which side of each thread the viewer is on, without a query per row.
            ->with(['project.team.clientProfile', 'student', 'latestMessage', 'members'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get()
            /*
             * A completed project's thread is archived: still listed for its
             * history, but below every active conversation, so it is never
             * the one the inbox opens on (spec 2026-12-02). A stable sort, so
             * each group keeps its newest-first order.
             */
            ->sortBy(fn (Conversation $thread): int => $thread->isArchived() ? 1 : 0)
            ->values();

        $active = $conversation ?? $threads->first();

        if ($active !== null) {
            abort_unless($active->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);

            /*
             * A thread that has dropped out of the list is not opened by its
             * own URL either — but this is a redirect and not a 404.
             *
             * 404 was wrong, and wrong in a way that cost an evening. The
             * thread exists, the person asking is a participant of it, and the
             * only reason it is not on screen is a rule the platform applied
             * on their behalf. "Not found" tells them their messaging is
             * broken. It fires on an ordinary bookmark, on the back button,
             * and on any link written before the contract was signed — so it
             * looked like the inbox failing at random rather than one thread
             * being closed off on purpose.
             */
            if (! $threads->contains($active->getKey())) {
                Inertia::flash('toast', [
                    'type' => 'success',
                    'message' => __('That conversation is closed while :name is under contract elsewhere. It comes back when that build is finished.', [
                        'name' => $active->student->name,
                    ]),
                ]);

                return redirect()->route('messages.index', [
                    'current_team' => $currentTeam->slug,
                ]);
            }

            /*
             * A thread opened before its student created a team picks the team
             * up here, so the creator can invite teammates into it. Attaching
             * lets nobody in by itself.
             */
            $active->adoptStudentTeam();

            /*
             * Reactions come with the messages: without this the summary runs
             * a query per bubble. 'messages.hides' is the same story for
             * isHiddenFor(), and 'messages.replyTo.sender' for the quoted line
             * above a reply.
             */
            $active->load([
                'messages.sender',
                'messages.reactions',
                'messages.hides',
                'messages.replyTo.sender',
                'project.team.clientProfile',
                'student',
                'studentTeam',
                'members',
            ]);

            $readBefore = $active->readMarkerFor($user);
            $active->markReadFor($user);

            /*
             * Reading moves this side's one marker, so the badge drops for
             * everyone who shares it — this person's other tabs and, in a
             * group chat, their teammates. Only when it actually moved: the
             * thread's own polls come back here every thirty seconds.
             */
            if ($active->readMarkerFor($user) !== $readBefore) {
                $this->unread->handle($active->sharingReadMarkerWith($user));
            }
        }

        return Inertia::render('messaging/index', [
            /*
             * Whether a call can be placed at all. The screen hides the button
             * rather than offering one that 404s — MeetingController gates on
             * the same three values.
             */
            'videoEnabled' => (bool) config('agora.enabled')
                && filled(config('agora.app_id'))
                && filled(config('agora.app_certificate')),
            /*
             * The group-chat panel at the foot of the thread list: who is in
             * the open thread's group chat, and — for the team's creator —
             * which teammates can still be invited. See groupState().
             */
            'group' => $this->groupState($active, $user),
            /*
             * The scheduler's limits: dates up to 21 days ahead
             * (App\Support\MeetingScheduling). The server enforces it; this
             * only lets the form say so before anything is sent.
             */
            'scheduling' => fn (): array => MeetingScheduling::forScreen(),
            'threads' => $threads->map(fn (Conversation $thread) => [
                'id' => $thread->id,
                'title' => $this->counterpartName($thread, $user),
                'subtitle' => $thread->project->title,
                'preview' => str($thread->latestMessage?->body ?? '')->limit(60)->toString(),
                'at' => $thread->last_message_at?->diffForHumans(short: true),
                'isUnread' => $thread->isUnreadFor($user),
                'isActive' => $active !== null && $thread->id === $active->id,
                'isArchived' => $thread->isArchived(),
            ])->values()->all(),

            'active' => $active === null ? null : [
                'id' => $active->id,
                'title' => $this->counterpartName($active, $user),
                /* Shown under the name (owner, 2026-10-09). */
                'counterpartDeactivated' => $this->counterpartIsDeactivated($active, $user),
                'project' => $active->project->title,
                /*
                 * Booked calls nobody has joined yet, soonest first. A call
                 * that was cancelled leaves this list; the thread says so in a
                 * three-second notice instead (App\Events\MeetingCancelled),
                 * never as a stored message (owner, 2026-12-03).
                 */
                'meetings' => $active->meetings()->upcoming()->get()
                    ->map(fn (Meeting $meeting) => [
                        'id' => $meeting->id,
                        'scheduledAt' => $meeting->scheduled_at?->toIso8601String(),
                        'scheduledFor' => $meeting->scheduled_at?->diffForHumans(),
                        'isMine' => $meeting->created_by === $user->id,
                    ])->values()->all(),
                /*
                 * One active scheduled meeting per conversation (spec
                 * 2026-12-04): while it holds the slot nobody here sees the
                 * Schedule option, only its Reschedule and Cancel schedule.
                 * MeetingController::store refuses a second one either way.
                 */
                'canSchedule' => ! MeetingScheduling::hasActiveBooking($active),
                /* A call running now, so anybody who missed the ring can join. */
                'call' => $this->callInProgress($active),
                /*
                 * Why nobody can write here yet, or null once both sides have
                 * accepted each other. The screen swaps the composer and the
                 * call buttons for this line while it is set.
                 */
                'chatLock' => $active->chatLockReason($user),
                /* Its project was completed: the thread is history now (Conversation::isArchived). */
                'isArchived' => $active->isArchived(),
                /*
                 * Messages this viewer removed for themselves are not sent at
                 * all, rather than sent and hidden in the browser: the body is
                 * the thing they asked to stop seeing.
                 */
                'messages' => $active->messages
                    ->reject(fn (Message $message) => $message->isHiddenFor($user))
                    ->map(fn (Message $message) => [
                        'id' => $message->id,
                        'body' => $message->body,
                        'author' => $message->sender?->name ?? 'Removed account',
                        /*
                     * Read through User::avatarUrl(), never off users.avatar:
                     * the uploaded picture has to win over the one Google gave
                     * us, here and on every other screen.
                     */
                        'authorAvatarUrl' => $message->sender?->avatarUrl(),
                        'isMine' => $message->user_id === $user->id,
                        'at' => $message->created_at?->diffForHumans(short: true),
                        'isEdited' => $message->isEdited(),
                        'isRemoved' => $message->isRemoved(),
                        // The client counts down against this rather than being
                        // told "too late" only on the next reload.
                        'editableUntil' => $message->editableUntilMs(),
                        'imageUrl' => $message->attachment_path === null
                            ? null
                            : route('messages.image', [
                                'current_team' => $currentTeam,
                                'conversation' => $active,
                                'message' => $message,
                            ]),
                        'reactions' => $message->reactionSummary($user),
                        'replyTo' => $message->replyPreview(),
                    ])->values()->all(),
                /*
                 * What the thread is actually about, beside it. Every figure
                 * here is read off the agreement — there is no panel of
                 * "recent files" or "shared links" because the platform
                 * stores neither, and a panel of invented rows is worse than
                 * no panel at all.
                 */
                'intel' => $this->intel($active),
                // The picker's buttons, so the set lives in one place.
                'reactionChoices' => MessageReaction::ALLOWED,
            ],
        ]);
    }

    /**
     * Open — or reopen — the thread for a posting and a student.
     *
     * Called from the applicants screen on the client side and from a posting
     * on the student side, so neither has to know whether a thread exists yet.
     */
    public function store(Request $request, Team $currentTeam): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $project = Project::findOrFail($validated['project_id']);
        $student = User::findOrFail($validated['user_id']);

        /*
         * The application is the introduction. Without one there is no reason
         * for these two accounts to be able to write to each other, so there
         * is no thread to open.
         */
        abort_unless(
            Application::query()
                ->where('project_id', $project->id)
                ->where('user_id', $student->id)
                ->exists(),
            HttpResponse::HTTP_FORBIDDEN,
        );

        // And the person asking has to be one of the two sides.
        abort_unless(
            $student->id === $user->id || $user->belongsToTeam($project->team),
            HttpResponse::HTTP_FORBIDDEN,
        );

        $conversation = Conversation::firstOrCreate([
            'project_id' => $project->id,
            'user_id' => $student->id,
        ]);

        /* Whoever the student is working with comes in with them. */
        $conversation->adoptStudentTeam();

        return redirect()->route('messages.show', [
            'current_team' => $currentTeam,
            'conversation' => $conversation,
        ]);
    }

    /**
     * Post a message into a thread.
     */
    public function send(SendMessageRequest $request, Team $currentTeam, Conversation $conversation): RedirectResponse
    {
        $user = $request->user();

        abort_unless($conversation->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);

        /* Nobody writes until both sides have accepted each other (Conversation::isOpenForChat). */
        if (! $conversation->isOpenForChat()) {
            throw ValidationException::withMessages(['body' => $conversation->chatLockReason($user)]);
        }

        /*
         * Read before anything is written. Once the new message exists the
         * thread is unread by definition, and the answer decides whether this
         * is a thread waking up — worth a bell — or the next line of a
         * conversation the other side has yet to catch up on.
         */
        $wasAlreadyUnread = $this->notify->wasAlreadyUnread($conversation, $user);

        // Stored before the transaction: writing the file is not something a
        // rollback could undo anyway, and a failed upload should stop here.
        $attachment = $request->hasFile('image')
            ? $request->file('image')->store('message-images/'.$conversation->id, 'public')
            : null;

        $message = DB::transaction(function () use ($conversation, $user, $request, $attachment): Message {
            $message = $conversation->messages()->create([
                'user_id' => $user->id,
                'body' => $request->validated('body'),
                'attachment_path' => $attachment,
                // Validated against this thread, so it cannot quote another.
                'reply_to_message_id' => $request->validated('reply_to_message_id'),
            ]);

            $conversation->forceFill(['last_message_at' => now()])->save();

            /*
             * Sending counts as reading your own side, so a thread never comes
             * back unread to the person who just wrote in it.
             */
            $conversation->load('latestMessage');
            $conversation->markReadFor($user);

            return $message;
        });

        /*
         * Broadcast after the transaction commits. Firing inside it would let
         * the other side be told about a message that a rollback then undid.
         *
         * Through AnnounceMessage rather than dispatched directly: the message
         * is already saved, so a broadcaster that is down must not turn a
         * delivered message into an error page.
         */
        $this->announce->handle($message);
        $this->notify->handle($message, $wasAlreadyUnread);

        /* Every other participant's chat badge gains a line, wherever they are on the site. */
        $this->unread->handle($conversation->participants()->reject(fn (User $participant): bool => $participant->is($user)));

        return back();
    }

    /**
     * Change the wording of a message already sent.
     *
     * The sender's alone: the other side of a thread must never be able to
     * rewrite what was said to them. A removed message is past editing.
     */
    public function edit(
        EditMessageRequest $request,
        Team $currentTeam,
        Conversation $conversation,
        Message $message,
    ): RedirectResponse {
        $this->authoriseOwnMessage($request->user(), $conversation, $message);

        abort_if($message->isRemoved(), HttpResponse::HTTP_FORBIDDEN);

        /*
         * The window is enforced here, not in the browser. The button hiding
         * itself is a courtesy; this is the rule.
         */
        abort_unless($message->isWithinEditWindow(), HttpResponse::HTTP_FORBIDDEN);

        $message->forceFill([
            'body' => $request->validated('body'),
            'edited_at' => now(),
        ])->save();

        $this->announce->handle($message);

        return back();
    }

    /**
     * Take a message back.
     *
     * The row stays where it was and says so. A conversation is a record of
     * what passed between two parties, and a line that vanishes without trace
     * rewrites that record — so the words go, the fact of them does not.
     */
    public function remove(
        Request $request,
        Team $currentTeam,
        Conversation $conversation,
        Message $message,
    ): RedirectResponse {
        $this->authoriseOwnMessage($request->user(), $conversation, $message);

        if ($message->attachment_path !== null) {
            Storage::disk('public')->delete($message->attachment_path);
        }

        $message->forceFill([
            'body' => null,
            'attachment_path' => null,
            'removed_at' => now(),
        ])->save();

        $message->reactions()->delete();

        $this->announce->handle($message);

        /* A line taken back before it was read stops counting as unread. */
        $this->unread->handle($conversation->participants()->reject(fn (User $participant): bool => $participant->is($request->user())));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Message removed.')]);

        return back();
    }

    /**
     * Remove a message from this viewer's own thread.
     *
     * The other half of removal. remove() takes a message back from everybody
     * and is the sender's alone; this hides one line for the person who asked
     * and changes nothing for anybody else — so it is open to either side, and
     * to somebody else's message as readily as your own.
     *
     * Nothing is broadcast: no other participant's screen has changed.
     */
    public function hide(
        Request $request,
        Team $currentTeam,
        Conversation $conversation,
        Message $message,
    ): RedirectResponse {
        $user = $request->user();

        abort_unless($conversation->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);
        abort_unless($message->conversation_id === $conversation->id, HttpResponse::HTTP_NOT_FOUND);

        $message->hides()->firstOrCreate(['user_id' => $user->id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Message removed for you.')]);

        return back();
    }

    /**
     * Add or take back a reaction.
     *
     * Pressing the same one twice removes it, which is what a reaction toggle
     * means everywhere else. Either participant may react — unlike editing,
     * reacting is a reply, not a rewrite.
     */
    public function react(
        ReactToMessageRequest $request,
        Team $currentTeam,
        Conversation $conversation,
        Message $message,
    ): RedirectResponse {
        $user = $request->user();

        abort_unless($conversation->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);
        abort_unless($message->conversation_id === $conversation->id, HttpResponse::HTTP_NOT_FOUND);
        abort_if($message->isRemoved(), HttpResponse::HTTP_FORBIDDEN);
        abort_unless($conversation->isOpenForChat(), HttpResponse::HTTP_FORBIDDEN);

        $emoji = $request->validated('emoji');

        $existing = $message->reactions()
            ->where('user_id', $user->id)
            ->where('emoji', $emoji)
            ->first();

        if ($existing !== null) {
            $existing->delete();

            $this->announce->handle($message);

            return back();
        }

        $message->reactions()->create([
            'user_id' => $user->id,
            'emoji' => $emoji,
        ]);

        $this->announce->handle($message);

        return back();
    }

    /**
     * Guard the two actions only a message's own sender may take.
     */
    protected function authoriseOwnMessage(
        User $user,
        Conversation $conversation,
        Message $message,
    ): void {
        abort_unless($conversation->isParticipant($user), HttpResponse::HTTP_FORBIDDEN);

        // A message id from another thread must not resolve here.
        abort_unless($message->conversation_id === $conversation->id, HttpResponse::HTTP_NOT_FOUND);

        abort_unless($message->wasSentBy($user), HttpResponse::HTTP_FORBIDDEN);
    }

    /**
     * The call somebody is in on this thread right now, if any.
     *
     * The ring lasts 45 seconds and the live invitation only reaches whoever
     * has the thread open. Anyone who declined, missed it, or opened the
     * thread later still needs a way into the call the rest of the group is
     * in, and this is it.
     *
     * @return array{id: int, people: list<string>}|null
     */
    protected function callInProgress(Conversation $conversation): ?array
    {
        $meeting = $conversation->meetings()
            ->inProgress()
            ->with(['attendees' => fn ($attendees) => $attendees->present()->with('user')])
            ->first();

        if ($meeting === null) {
            return null;
        }

        return [
            'id' => $meeting->id,
            'people' => $meeting->attendees
                ->map(fn (MeetingAttendee $attendee): ?string => $attendee->user?->name)
                ->filter()
                ->values()
                ->all(),
        ];
    }

    /**
     * What the group-chat panel shows for the open thread.
     *
     * `people` is the student side of the chat: the thread's student first,
     * then the teammates the creator invited. `invitable` is only filled for
     * the creator, and lists the teammates not in yet. `needsTeam` tells the
     * thread's student why there is nobody to invite — no team yet — rather
     * than leaving an empty panel.
     *
     * @return array{isGroup: bool, teamName: string|null, canManage: bool, needsTeam: bool, isThreadOwner: bool, people: list<array{id: int, name: string, isCreator: bool, isThreadOwner: bool}>, invitable: list<array{id: int, name: string}>}
     */
    protected function groupState(?Conversation $active, User $user): array
    {
        $state = [
            'isGroup' => false,
            'teamName' => null,
            'canManage' => false,
            'needsTeam' => false,
            'isThreadOwner' => false,
            'people' => [],
            'invitable' => [],
        ];

        if ($active === null) {
            return $state;
        }

        $team = $active->studentTeam;
        $members = $active->groupMembers();

        $state['isThreadOwner'] = $active->user_id === $user->id;
        $state['needsTeam'] = $state['isThreadOwner']
            && $team === null
            && ($user->currentTeam === null || $user->currentTeam->isSolo())
            /* A Tier II student works alone (spec 2026-12-06): no "you need a team" banner. */
            && ! ($user->isStudent() && StudentTier::isTierTwo($user));

        if ($team === null) {
            return $state;
        }

        $owner = $team->owner();
        $canManage = $active->canManageGroup($user);

        $state['teamName'] = $team->name;
        $state['isGroup'] = $members->isNotEmpty();
        $state['canManage'] = $canManage;

        $state['people'] = collect([$active->student])
            ->merge($members)
            ->filter()
            ->unique('id')
            ->map(fn (User $person): array => [
                'id' => $person->id,
                'name' => $person->name,
                'isCreator' => $owner !== null && $owner->is($person),
                'isThreadOwner' => $person->id === $active->user_id,
            ])
            ->values()
            ->all();

        if ($canManage) {
            $inChat = collect($state['people'])->pluck('id');

            $state['invitable'] = $team->members()
                ->orderBy('users.name')
                ->get()
                ->reject(fn (User $teammate): bool => $inChat->contains($teammate->id))
                ->map(fn (User $teammate): array => ['id' => $teammate->id, 'name' => $teammate->name])
                ->values()
                ->all();
        }

        return $state;
    }

    /**
     * Determine if the account on the other side of the thread is deactivated.
     */
    protected function counterpartIsDeactivated(Conversation $conversation, User $user): bool
    {
        $counterpart = $conversation->sideFor($user) === UserRole::Student
            ? $conversation->project->team->owner()
            : $conversation->student;

        return (bool) $counterpart?->isDeactivated();
    }

    /**
     * Name the other side of a thread from one participant's point of view.
     */
    protected function counterpartName(Conversation $conversation, User $user): string
    {
        if ($conversation->sideFor($user) === UserRole::Student) {
            return $conversation->project->team->clientProfile?->business_name
                ?? $conversation->project->team->name;
        }

        return $conversation->student->name;
    }
}
