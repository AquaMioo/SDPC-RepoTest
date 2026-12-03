<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\MeetingFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A video meeting held on one project conversation.
 *
 * The row is the record; the Agora channel is not. A channel exists only while
 * somebody is connected to it, so the platform's own view of what happened —
 * who called, when, and whether it ended — lives here or nowhere.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $created_by
 * @property string $channel_name
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $started_at
 * @property Carbon|null $ended_at
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property-read User|null $canceller
 * @property-read Collection<int, MeetingAttendee> $attendees
 */
class Meeting extends Model
{
    /** @use HasFactory<MeetingFactory> */
    use HasFactory;

    /**
     * How long after its booked time a meeting nobody has joined is still on
     * the thread, for somebody running late — and so how long it still holds
     * the thread's one booking (activeBooking()).
     */
    public const LATE_GRACE_MINUTES = 60;

    protected $fillable = [
        'conversation_id',
        'created_by',
        'channel_name',
        'scheduled_at',
        'started_at',
        'ended_at',
    ];

    /**
     * The thread this call belongs to, which is also what decides who may join.
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * Whoever started it. Either side of a thread may.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get who cancelled the call; null when the platform did, because its
     * project was completed.
     *
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Everyone who has joined, including those who have since left.
     *
     * @return HasMany<MeetingAttendee, $this>
     */
    public function attendees(): HasMany
    {
        return $this->hasMany(MeetingAttendee::class);
    }

    /**
     * Calls somebody is in right now.
     *
     * Started, not ended, and at least one person still present. A call whose
     * last person closed the tab never gets an ended_at, and this is what
     * stops it being offered to join forever.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function inProgress(Builder $query): void
    {
        $query->whereNotNull('started_at')
            ->whereNull('ended_at')
            ->whereHas('attendees', fn (Builder $attendee) => $attendee->present());
    }

    /**
     * Booked meetings still worth showing on a thread.
     *
     * The hour of grace is deliberate: somebody running late for their own
     * meeting should still find it in the thread rather than watch it vanish
     * at the appointed minute.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function upcoming(Builder $query): void
    {
        $query->whereNotNull('scheduled_at')
            ->whereNull('started_at')
            ->whereNull('ended_at')
            ->where('scheduled_at', '>=', now()->subMinutes(self::LATE_GRACE_MINUTES))
            ->orderBy('scheduled_at');
    }

    /**
     * The booking that still holds a thread's one schedule (spec 2026-12-04).
     *
     * A project conversation has one active scheduled meeting at a time: a
     * booking still on the thread (upcoming(): not joined, not cancelled, and
     * no more than LATE_GRACE_MINUTES past its time), or a booked call that
     * somebody joined and is still in (inProgress()). It stops being active
     * when it is cancelled, when its call ends (the last person leaves), or
     * when its time has passed by the grace with nobody joining — and then
     * the thread can book again. The row itself is kept as history.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function activeBooking(Builder $query): void
    {
        $query->whereNotNull('scheduled_at')
            ->whereNull('ended_at')
            ->where(fn (Builder $active) => $active
                ->where(fn (Builder $booked) => $booked
                    ->whereNull('started_at')
                    ->where('scheduled_at', '>=', now()->subMinutes(self::LATE_GRACE_MINUTES)))
                ->orWhere(fn (Builder $running) => $running
                    ->whereNotNull('started_at')
                    ->whereHas('attendees', fn (Builder $attendee) => $attendee->present())));
    }

    /**
     * Whether the call was cancelled before anybody joined it.
     */
    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /**
     * Call off every booked call nobody has joined yet on the given threads.
     *
     * Completing a project archives its conversation (spec 2026-12-02), and a
     * call still booked there is closed with it (spec 2026-12-03): marked
     * cancelled by nobody — the platform did it — and ended, so nothing offers
     * to join it again.
     *
     * @param  Builder<Conversation>|list<int>  $conversations
     */
    public static function cancelBookedOn(Builder|array $conversations, CarbonInterface $at): int
    {
        return static::query()
            ->whereIn('conversation_id', $conversations instanceof Builder ? (clone $conversations)->select('conversations.id') : $conversations)
            ->whereNotNull('scheduled_at')
            ->whereNull('started_at')
            ->whereNull('ended_at')
            ->update(['cancelled_at' => $at, 'cancelled_by' => null, 'ended_at' => $at]);
    }

    /**
     * Booked for later and not yet begun.
     *
     * A meeting stops being scheduled the moment somebody joins it, which is
     * what starting it means — the diary entry becomes a call in progress.
     */
    public function isScheduled(): bool
    {
        return $this->scheduled_at !== null && $this->started_at === null;
    }

    /**
     * Whether somebody may still join.
     *
     * A meeting that was never started is joinable — that is the invitation
     * case, where the row exists so the other side has something to accept.
     */
    public function isJoinable(): bool
    {
        return $this->ended_at === null;
    }

    /**
     * Record that this user is in the call, now.
     *
     * Joining, the heartbeat and rejoining after Leave all land here, so a
     * person has one row per call however often they drop in and out. An
     * upsert rather than read-then-write, so two tabs beating at once cannot
     * both try to insert.
     */
    public function markPresent(User $user): void
    {
        $now = now();

        MeetingAttendee::query()->upsert(
            [[
                'meeting_id' => $this->id,
                'user_id' => $user->id,
                'joined_at' => $now,
                'last_seen_at' => $now,
                'left_at' => null,
            ]],
            ['meeting_id', 'user_id'],
            ['last_seen_at', 'left_at'],
        );
    }

    /**
     * Record that this user has left, and close the call if they were the
     * last one in it.
     *
     * Returns whether this ended the call, so the caller knows to stop the
     * ringing on everybody else's screen.
     */
    public function markLeft(User $user): bool
    {
        $this->attendees()
            ->where('user_id', $user->id)
            ->whereNull('left_at')
            ->update(['left_at' => now()]);

        if ($this->ended_at !== null || $this->attendees()->present()->exists()) {
            return false;
        }

        /*
         * Conditional, so the last two people leaving together end the call
         * once and ring nobody off twice.
         */
        $ended = static::query()
            ->whereKey($this->id)
            ->whereNull('ended_at')
            ->update(['ended_at' => now()]);

        $this->refresh();

        return $ended === 1;
    }

    /**
     * May this user join this call?
     *
     * Delegates to the conversation rather than re-deriving the two sides, so
     * the call and the socket can never disagree about who belongs here.
     * App\Broadcasting\ConversationChannel asks the same question.
     */
    public function isParticipant(User $user): bool
    {
        return $this->conversation !== null
            && $this->conversation->isParticipant($user);
    }

    /**
     * A fresh Agora channel name.
     *
     * Random rather than derived from the conversation, so a token minted for
     * a finished call cannot be replayed into the next one on the same thread.
     */
    public static function newChannelName(): string
    {
        return 'sdpc-'.Str::lower(Str::random(24));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }
}
