import { Head, router, useForm, usePage, usePoll } from '@inertiajs/react';
import { useEcho } from '@laravel/echo-react';
import {
    CalendarPlusIcon,
    CalendarXIcon,
    ImageIcon,
    LockSimpleIcon,
    ImagesIcon,
    PaperPlaneRightIcon,
    SmileyIcon,
    UsersThreeIcon,
    VideoCameraIcon,
    XIcon,
} from '@phosphor-icons/react';
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

import InputError from '@/components/input-error';
import EmptyInbox from '@/components/messaging/empty-inbox';
import MeetingTimePicker from '@/components/messaging/meeting-time-picker';
import MessageRow from '@/components/messaging/message-row';
import type { ChatMessage } from '@/components/messaging/message-row';
import { Btn } from '@/components/sdpc/btn';
import { Input } from '@/components/sdpc/input';
import { Panel, PanelKicker } from '@/components/sdpc/panel';
import { DeactivatedTag } from '@/components/sdpc/ratings';
import { useCurrentTeam } from '@/hooks/use-current-team';
import {
    CALL_WINDOW_CLOSED,
    callWindowUrl,
    openCallWindow,
    showCall,
} from '@/lib/call-window';
import {
    defaultMeetingTime,
    meetingTimeProblem,
    toLocalValue,
} from '@/lib/meeting-schedule';
import {
    cancel as cancelMeeting,
    reschedule as rescheduleMeeting,
    store as startMeeting,
} from '@/routes/meetings';
import {
    edit as editMessage,
    hide as hideMessage,
    react as reactToMessage,
    remove as removeMessageRoute,
    send as sendMessage,
    show as showThread,
} from '@/routes/messages';
import {
    destroy as removeFromChat,
    store as inviteToChat,
} from '@/routes/messages/members';

const MUTED = (pct: number) =>
    `color-mix(in srgb, var(--color-text) ${pct}%, transparent)`;

type Thread = {
    id: number;
    title: string;
    subtitle: string;
    preview: string;
    at: string | null;
    isUnread: boolean;
    isActive: boolean;
    /** Its project was completed: kept for its history, read-only, listed last. */
    isArchived: boolean;
};

/** The group-chat panel at the foot of the thread list. */
type GroupState = {
    /** At least one teammate has been invited into the open thread. */
    isGroup: boolean;
    teamName: string | null;
    /** The viewer created the thread's team, so they choose who is in. */
    canManage: boolean;
    /** The viewer owns the thread and has no team to invite from yet. */
    needsTeam: boolean;
    isThreadOwner: boolean;
    /** The student side of the chat: the thread's student, then invitees. */
    people: {
        id: number;
        name: string;
        isCreator: boolean;
        isThreadOwner: boolean;
    }[];
    /** Teammates the creator can still invite. */
    invitable: { id: number; name: string }[];
};

type Props = {
    /** False when the platform holds no Agora credentials. */
    videoEnabled: boolean;
    group: GroupState;
    threads: Thread[];
    /**
     * This person's booking limits (App\Support\MeetingScheduling): three
     * per 24-hour scheduling period, dates up to 21 days ahead.
     */
    scheduling: {
        used: number;
        max: number;
        remaining: number;
        /** When the current period ends; null while none is running. */
        resetsAt: string | null;
        maxDaysAhead: number;
    };
    active: {
        id: number;
        title: string;
        project: string;
        meetings: {
            id: number;
            scheduledAt: string | null;
            scheduledFor: string | null;
            isMine: boolean;
        }[];
        /** A call somebody is in right now, and who. */
        call: { id: number; people: string[] } | null;
        /**
         * Why nobody can write here yet — both sides have to accept each
         * other first — or null once the thread is open.
         */
        chatLock: string | null;
        /** Its project was completed, so the thread is archived (chatLock says so). */
        isArchived: boolean;
        /** The other side's account was deactivated by an administrator. */
        counterpartDeactivated: boolean;
        messages: ChatMessage[];
        reactionChoices: string[];
        /** Null until there is a signed agreement to report on. */
        intel: {
            title: string | null;
            progress: number;
            due: string | null;
            open: number;
            reference: string;
        } | null;
    } | null;
};

/** A short row of emoji for the composer, not a full keyboard. */
const QUICK_EMOJI = [
    '😀',
    '😂',
    '🙏',
    '👍',
    '🎉',
    '🔥',
    '❤️',
    '😢',
    '👀',
    '✅',
];

/**
 * How an action on one message goes out: re-read the thread and the list, and
 * leave everything else on the page alone.
 *
 * Without `only` and preserveState a router visit is a whole page load as far
 * as the screen is concerned. Every prop was rebuilt, NavigationSkeleton drew
 * over the thread once it passed 300ms, and the page's own state was thrown
 * away — the open picker, a half-typed draft, even a video call in progress.
 * That was the "reload" on every reaction.
 */
const IN_PLACE = {
    preserveScroll: true,
    preserveState: true,
    only: ['threads', 'active'],
};

/** How long a cancelled call's notice stays in the conversation (owner, 2026-12-03). */
const CANCEL_NOTICE_MS = 3000;

/** A booked call's time for the cancellation notice: "Fri, Dec 5, 3:00 PM". */
function noticeTime(iso: string | null): string {
    return iso === null
        ? 'its booked time'
        : new Date(iso).toLocaleString(undefined, {
              weekday: 'short',
              month: 'short',
              day: 'numeric',
              hour: 'numeric',
              minute: '2-digit',
          });
}

/** When the current scheduling period ends, on the viewer's clock. */
function resetTime(iso: string): string {
    return new Date(iso).toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
}

type Reaction = { emoji: string; count: number; reacted: boolean };

/**
 * The same toggle ConversationController::react makes, applied ahead of it.
 *
 * Pressing an emoji you have already left takes yours away (and the chip with
 * it when nobody else is left on it); anything else adds yours. A new emoji
 * joins at the end, which is where the server's grouping puts it too, so the
 * row does not jump when the real answer arrives.
 */
function toggleReaction(reactions: Reaction[], emoji: string): Reaction[] {
    const existing = reactions.find((reaction) => reaction.emoji === emoji);

    if (existing === undefined) {
        return [...reactions, { emoji, count: 1, reacted: true }];
    }

    return reactions
        .map((reaction) =>
            reaction.emoji !== emoji
                ? reaction
                : {
                      ...reaction,
                      count: reaction.count + (reaction.reacted ? -1 : 1),
                      reacted: !reaction.reacted,
                  },
        )
        .filter((reaction) => reaction.count > 0);
}

/**
 * Messaging, shared by both modules.
 *
 * A thread exists per posting and student, so the list is a list of working
 * relationships rather than an address book. New messages arrive by polling —
 * there is no websocket server in this stack, and a five second poll is
 * honest about that rather than pretending to be live.
 */
export default function Messages({
    videoEnabled,
    group,
    threads,
    scheduling: schedulingLimit,
    active,
}: Props) {
    /* Filters what is already on screen; it never asks the server. */
    const [find, setFind] = useState('');
    /* An invite or removal on its way to the server. */
    const [groupBusy, setGroupBusy] = useState(false);
    const team = useCurrentTeam();
    const viewerId = usePage<{ auth?: { user?: { id: number } | null } }>()
        .props.auth?.user?.id;
    const endRef = useRef<HTMLDivElement>(null);
    const scrollRef = useRef<HTMLDivElement>(null);
    /*
     * How far the thread was from its own bottom when the reply quote went
     * up or came down. The quote makes the composer taller, the composer
     * shortens the thread, and without holding this the conversation slid
     * out from under whoever was reading it (QA 2026-09-20).
     */
    const keepFromBottom = useRef(0);
    const imageRef = useRef<HTMLInputElement>(null);

    /*
     * The thread arrives over a socket, so a message shows up as it is sent
     * rather than on the next tick of a timer.
     *
     * The poll stays as a backstop at a much longer interval: Reverb is a
     * separate process someone has to start, and a chat that silently stops
     * updating when it is not running is worse than one that is briefly slow.
     */
    /* The header's chat badge rides along, so it stays right without Reverb too. */
    usePoll(30000, {
        only: ['threads', 'active', 'unreadMessages', 'scheduling'],
    });

    /*
     * Calls run in a window of their own (lib/call-window, pages/messaging/call),
     * so this screen only offers them.
     *
     * A call running on the open thread arrives as `active.call`, re-read
     * when the thread's channel says one started. It deliberately carries no
     * token: joining asks the server for one, where the participant check
     * runs again against the authenticated user rather than against whoever
     * the socket happens to belong to.
     */
    const [dismissedCall, setDismissedCall] = useState<number | null>(null);
    const [callBusy, setCallBusy] = useState(false);
    const [scheduling, setScheduling] = useState(false);
    const [scheduledAt, setScheduledAt] = useState('');
    /* The booked call whose time is being changed, and the new time picked. */
    const [rescheduling, setRescheduling] = useState<number | null>(null);
    const [rescheduleAt, setRescheduleAt] = useState('');
    /* The booked call whose cancellation is waiting to be confirmed. */
    const [cancelling, setCancelling] = useState<number | null>(null);

    /*
     * A cancelled call is announced in its conversation for exactly three
     * seconds and then goes (owner, 2026-12-03). It is never written to the
     * conversation's messages: it lives only here, in the page's state.
     */
    const [cancelNotice, setCancelNotice] = useState<{
        conversationId: number;
        text: string;
    } | null>(null);
    const cancelNoticeTimer = useRef<number | null>(null);

    const showCancelNotice = (conversationId: number, text: string) => {
        if (cancelNoticeTimer.current !== null) {
            window.clearTimeout(cancelNoticeTimer.current);
        }

        setCancelNotice({ conversationId, text });
        cancelNoticeTimer.current = window.setTimeout(() => {
            setCancelNotice(null);
            cancelNoticeTimer.current = null;
        }, CANCEL_NOTICE_MS);
    };

    useEffect(
        () => () => {
            if (cancelNoticeTimer.current !== null) {
                window.clearTimeout(cancelNoticeTimer.current);
            }
        },
        [],
    );

    /*
     * Three bookings per 24-hour scheduling period. The server holds the
     * count; the thread's poll re-reads it, so the form opens again by itself
     * once the period has run out.
     */
    const schedulingLocked = schedulingLimit.remaining <= 0;

    /* The running call to offer, unless this person waved it away. */
    const runningCall =
        active?.call && active.call.id !== dismissedCall ? active.call : null;

    /**
     * These endpoints answer in JSON rather than with an Inertia page, so they
     * are fetched directly. Laravel checks X-XSRF-TOKEN against the cookie it
     * set, which is why the header is read back out of document.cookie.
     */
    const sendJson = (
        url: string,
        method = 'POST',
        body?: Record<string, unknown>,
        keepalive = false,
    ) => {
        const xsrf = document.cookie
            .split('; ')
            .find((entry) => entry.startsWith('XSRF-TOKEN='))
            ?.split('=')[1];

        return fetch(url, {
            method,
            credentials: 'same-origin',
            /* Lets a leave sent while the tab is closing still arrive. */
            keepalive,
            body: body === undefined ? undefined : JSON.stringify(body),
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(xsrf ?? ''),
            },
        });
    };

    const postJson = async (
        url: string,
        method = 'POST',
        body?: Record<string, unknown>,
    ) => {
        const response = await sendJson(url, method, body);

        if (!response.ok) {
            throw new Error(
                `The call could not be placed (${response.status}).`,
            );
        }

        return response.json();
    };

    /**
     * Start a call, or join the one already running on the thread.
     *
     * The call opens in a window of its own (messaging/call), so the chat
     * stays usable here. The window is opened first, blank, straight from the
     * click — a browser only allows that as the direct result of one — and
     * pointed at the call once the server has created it.
     */
    const startCall = async () => {
        if (active === null || callBusy) {
            return;
        }

        const target = openCallWindow();

        if (target === null) {
            return;
        }

        setCallBusy(true);

        try {
            const body = await postJson(
                startMeeting.url({
                    current_team: team.slug,
                    conversation: active.id,
                }),
            );

            showCall(target, team.slug, body.meeting.id);
        } catch {
            /* Nothing has been created; the blank window goes away again. */
            target.close();
        } finally {
            setCallBusy(false);
        }
    };

    /* The call window closing: the thread re-reads whether a call is still on. */
    useEffect(() => {
        const onMessage = (event: MessageEvent) => {
            if (
                event.origin === window.location.origin &&
                event.data === CALL_WINDOW_CLOSED
            ) {
                router.reload({ only: ['active'] });
            }
        };

        window.addEventListener('message', onMessage);

        return () => window.removeEventListener('message', onMessage);
    }, []);

    const scheduleCall = async () => {
        if (
            active === null ||
            callBusy ||
            schedulingLocked ||
            meetingTimeProblem(scheduledAt) !== null
        ) {
            return;
        }

        setCallBusy(true);

        try {
            const response = await sendJson(
                startMeeting.url({
                    current_team: team.slug,
                    conversation: active.id,
                }),
                'POST',
                /*
                 * The picker gives local wall-clock time with no zone. Sending
                 * the browser's own offset means the server stores the instant
                 * the person meant, not the same digits in UTC.
                 */
                { scheduled_at: new Date(scheduledAt).toISOString() },
            );

            if (!response.ok) {
                /* Refused — a past time, past 21 days, or the period's limit. */
                const body = await response.json().catch(() => null);

                toast.error(
                    body?.errors?.scheduled_at?.[0] ??
                        body?.message ??
                        'The call could not be scheduled.',
                );

                router.reload({ only: ['scheduling'] });

                return;
            }

            setScheduling(false);
            setScheduledAt('');

            /* The booked call belongs in the thread, and the period's count moved. */
            router.reload({ only: ['active', 'scheduling'] });
        } finally {
            setCallBusy(false);
        }
    };

    /**
     * Move a booked call to a new time (MeetingController::reschedule).
     *
     * The same meeting row gets the new time, so the old one stops being
     * offered anywhere; the server tells everyone else in the thread. A
     * refusal — a time in the past, or a call that has already started —
     * is said in a toast and the picker stays open.
     */
    const rescheduleCall = async (meetingId: number) => {
        if (meetingTimeProblem(rescheduleAt) !== null || callBusy) {
            return;
        }

        setCallBusy(true);

        try {
            const response = await sendJson(
                rescheduleMeeting.url({
                    current_team: team.slug,
                    meeting: meetingId,
                }),
                'PATCH',
                /* The browser's own offset, as when booking. */
                { scheduled_at: new Date(rescheduleAt).toISOString() },
            );

            if (!response.ok) {
                const body = await response.json().catch(() => null);

                toast.error(
                    body?.errors?.scheduled_at?.[0] ??
                        body?.message ??
                        'The call could not be rescheduled.',
                );

                return;
            }

            setRescheduling(null);
            setRescheduleAt('');
            toast.success('Call rescheduled. Everyone in the thread was told.');

            router.reload({ only: ['active'] });
        } finally {
            setCallBusy(false);
        }
    };

    /**
     * Call off a booked call (MeetingController::cancel, spec 2026-12-03).
     *
     * The call leaves the thread's list and a notice says so in the
     * conversation for three seconds; the server tells everyone else in the
     * conversation, live and in their bell. A refusal — the call already
     * started, ended or was cancelled — is said in a toast.
     */
    const cancelCall = async (meetingId: number) => {
        if (callBusy || active === null) {
            return;
        }

        const cancelled = active.meetings.find(
            (meeting) => meeting.id === meetingId,
        );

        setCallBusy(true);

        try {
            const response = await sendJson(
                cancelMeeting.url({
                    current_team: team.slug,
                    meeting: meetingId,
                }),
                'PATCH',
            );

            if (!response.ok) {
                const body = await response.json().catch(() => null);

                toast.error(
                    body?.errors?.meeting?.[0] ??
                        body?.message ??
                        'The call could not be cancelled.',
                );

                return;
            }

            setCancelling(null);
            setRescheduling(null);
            showCancelNotice(
                active.id,
                `You cancelled the call scheduled for ${noticeTime(cancelled?.scheduledAt ?? null)}. Everyone in the conversation was notified.`,
            );

            router.reload({ only: ['active'] });
        } finally {
            setCallBusy(false);
        }
    };

    /*
     * Join a running call in its own window. Straight from the click, so the
     * browser allows the window; the token is asked for there, behind the
     * thread's participant check.
     */
    const joinCall = (meetingId: number) => {
        openCallWindow(callWindowUrl(team.slug, meetingId));
    };

    /*
     * "Answer" on the ringing card (IncomingCallAlert) lands here with
     * ?join=<meeting>. Join once, then drop the parameter so a refresh does
     * not join again. The token is still asked for over HTTP, behind the
     * thread's participant check.
     */
    const answeredFromRing = useRef(false);

    useEffect(() => {
        const url = new URL(window.location.href);
        const meetingId = Number(url.searchParams.get('join'));

        if (!Number.isInteger(meetingId) || meetingId <= 0) {
            return;
        }

        /*
         * Deferred, and guarded inside the callback: StrictMode mounts the
         * effect twice, and the first timer is cleared before it fires, so
         * the guard has to be set by the run that actually joins.
         */
        const timer = window.setTimeout(() => {
            if (answeredFromRing.current) {
                return;
            }

            answeredFromRing.current = true;
            url.searchParams.delete('join');
            window.history.replaceState(window.history.state, '', url);

            void joinCall(meetingId);
        }, 0);

        return () => window.clearTimeout(timer);
        // Runs once, on the visit the ring started.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const form = useForm({
        body: '',
        image: null as File | null,
        // Null unless the composer is answering a particular message.
        reply_to_message_id: null as number | null,
    });

    /*
     * The attached picture, drawn inside the message box the way Messenger
     * shows it, rather than as a file name under it (QA 2026-09-20). An object
     * URL points at the file on this device, so nothing is uploaded until
     * Send; it is released as soon as the picture changes or goes.
     */
    const imagePreview = useMemo(
        () =>
            form.data.image === null
                ? null
                : URL.createObjectURL(form.data.image),
        [form.data.image],
    );

    useEffect(
        () => () => {
            if (imagePreview !== null) {
                URL.revokeObjectURL(imagePreview);
            }
        },
        [imagePreview],
    );

    /*
     * Also empties the hidden file input: left holding the old file, picking
     * the same picture again would not count as a change and nothing would
     * attach.
     */
    const clearImage = () => {
        form.setData('image', null);

        if (imageRef.current) {
            imageRef.current.value = '';
        }
    };

    /**
     * The message the composer is answering, quoted above the box until it is
     * sent or dismissed. Held as the whole message rather than its id so the
     * quote can be drawn without searching the thread for it again.
     */
    const [replyingTo, setReplyingTo] = useState<ChatMessage | null>(null);

    /** The message being edited, and the text as it stands mid-edit. */
    const [editing, setEditing] = useState<number | null>(null);
    const [draft, setDraft] = useState('');
    const [emojiOpen, setEmojiOpen] = useState(false);

    /*
     * A clock, so the Edit link retires itself when the window closes rather
     * than sitting there until something else causes a re-render.
     */
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        const tick = setInterval(() => setNow(Date.now()), 1000);

        return () => clearInterval(tick);
    }, []);

    /*
     * Land on the newest message, every time.
     *
     * The scroll box is driven directly rather than through
     * scrollIntoView(): that walks up every scrollable ancestor, so it used to
     * drag the whole page down as well as the thread. Setting scrollTop moves
     * one box and nothing else.
     */
    useEffect(() => {
        const box = scrollRef.current;

        if (box === null) {
            return;
        }

        box.scrollTop = box.scrollHeight;
    }, [active?.messages.length, active?.id]);

    /*
     * Put the thread back where it was looking after the quote changed the
     * composer's height. Before paint, so the conversation is never seen to
     * move — a plain effect would show one frame of the jump.
     */
    useLayoutEffect(() => {
        const box = scrollRef.current;

        if (box === null) {
            return;
        }

        box.scrollTop =
            box.scrollHeight - box.clientHeight - keepFromBottom.current;
    }, [replyingTo]);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        /*
         * form.processing is the important half of this guard.
         *
         * The box is only cleared once the server answers, so during that
         * round trip the text is still sitting there — and Enter reaches this
         * function directly from the textarea's onKeyDown, going around the
         * Send button that is already disabled. Pressing Enter twice sent the
         * same message twice, three times sent it three times.
         */
        if (form.processing) {
            return;
        }

        // A picture on its own is a message, so an empty box is only empty
        // when nothing is attached either.
        if (
            active === null ||
            (form.data.body.trim() === '' && form.data.image === null)
        ) {
            return;
        }

        form.post(
            sendMessage.url({
                current_team: team.slug,
                conversation: active.id,
            }),
            {
                preserveScroll: true,
                forceFormData: true,
                /*
                 * Only the thread and the list change when a message lands.
                 * Without this the whole page's props are rebuilt and sent
                 * back on every send, which is most of the pause between
                 * pressing Enter and seeing the line appear.
                 */
                only: ['threads', 'active'],
                onSuccess: () => {
                    form.reset('body', 'image', 'reply_to_message_id');

                    if (imageRef.current) {
                        imageRef.current.value = '';
                    }

                    setEmojiOpen(false);
                    setReplyingTo(null);
                },
            },
        );
    };

    const saveEdit = (messageId: number) => {
        if (active === null || draft.trim() === '') {
            return;
        }

        router.patch(
            editMessage.url({
                current_team: team.slug,
                conversation: active.id,
                message: messageId,
            }),
            { body: draft },
            {
                ...IN_PLACE,
                onSuccess: () => setEditing(null),
            },
        );
    };

    /**
     * Answer a particular message.
     *
     * The whole message is kept rather than its id, so the quote above the
     * composer can be drawn without hunting through the thread for it.
     */
    /** Where the thread is looking, before the composer changes height. */
    const rememberScroll = () => {
        const box = scrollRef.current;

        keepFromBottom.current =
            box === null
                ? 0
                : box.scrollHeight - box.scrollTop - box.clientHeight;
    };

    const startReply = (message: ChatMessage) => {
        rememberScroll();
        setReplyingTo(message);
        form.setData('reply_to_message_id', message.id);
    };

    const cancelReply = () => {
        rememberScroll();
        setReplyingTo(null);
        form.setData('reply_to_message_id', null);
    };

    /**
     * Remove a message from this account's own view.
     *
     * Not the same as removeMessage below, which takes it back from everybody.
     * Nothing is broadcast for this one: no other screen has changed.
     */
    const hideForMe = (messageId: number) => {
        if (active === null) {
            return;
        }

        router.post(
            hideMessage.url({
                current_team: team.slug,
                conversation: active.id,
                message: messageId,
            }),
            {},
            {
                ...IN_PLACE,
                onError: () =>
                    toast.error('That message could not be removed.'),
            },
        );
    };

    const removeMessage = (messageId: number) => {
        if (active === null) {
            return;
        }

        /*
         * The server answers a removal with a "Message removed." toast; this
         * only has to cover the case where it could not be done.
         */
        router.delete(
            removeMessageRoute.url({
                current_team: team.slug,
                conversation: active.id,
                message: messageId,
            }),
            {
                ...IN_PLACE,
                onError: () =>
                    toast.error('That message could not be removed.'),
            },
        );
    };

    /*
     * Group chat membership. Only the team's creator is offered these, and
     * the server checks it again. The toast saying who was added or removed
     * comes back with the response.
     */
    const GROUP_IN_PLACE = {
        ...IN_PLACE,
        only: ['threads', 'active', 'group'],
        onStart: () => setGroupBusy(true),
        onFinish: () => setGroupBusy(false),
        onError: (errors: Record<string, string>) =>
            toast.error(
                Object.values(errors)[0] ?? 'That could not be changed.',
            ),
    };

    const inviteMember = (memberId: number) => {
        if (active === null || groupBusy) {
            return;
        }

        router.post(
            inviteToChat.url({
                current_team: team.slug,
                conversation: active.id,
            }),
            { user_id: memberId },
            GROUP_IN_PLACE,
        );
    };

    const removeMember = (memberId: number) => {
        if (active === null || groupBusy) {
            return;
        }

        router.delete(
            removeFromChat.url({
                current_team: team.slug,
                conversation: active.id,
                member: memberId,
            }),
            GROUP_IN_PLACE,
        );
    };

    /*
     * The chip changes the moment it is pressed; the request only confirms it.
     * Inertia puts the old reactions back by itself if the server refuses.
     *
     * The other side does not wait on this either: the controller broadcasts
     * the change on the thread's channel, and ThreadChannel re-reads the
     * thread when it hears it — the same path a new message takes.
     */
    const react = (messageId: number, emoji: string) => {
        if (active === null) {
            return;
        }

        router
            .optimistic<Props>((props) =>
                props.active === null
                    ? {}
                    : {
                          active: {
                              ...props.active,
                              messages: props.active.messages.map((message) =>
                                  message.id === messageId
                                      ? {
                                            ...message,
                                            reactions: toggleReaction(
                                                message.reactions,
                                                emoji,
                                            ),
                                        }
                                      : message,
                              ),
                          },
                      },
            )
            .post(
                reactToMessage.url({
                    current_team: team.slug,
                    conversation: active.id,
                    message: messageId,
                }),
                { emoji },
                { ...IN_PLACE, only: ['active'] },
            );
    };

    const needle = find.trim().toLowerCase();
    const visible =
        needle === ''
            ? threads
            : threads.filter(
                  (thread) =>
                      thread.title.toLowerCase().includes(needle) ||
                      thread.subtitle.toLowerCase().includes(needle),
              );

    return (
        <>
            <Head title="Messages" />

            {/*
             * Keyed on the thread so switching threads leaves the old channel
             * and joins the new one, rather than listening to both.
             */}
            {active !== null && (
                <ThreadChannel
                    key={active.id}
                    conversationId={active.id}
                    onMeetingCancelled={(cancelled) => {
                        /* The one who cancelled was already shown theirs. */
                        if (cancelled.cancelledById === viewerId) {
                            return;
                        }

                        showCancelNotice(
                            active.id,
                            `${cancelled.cancelledByName ?? 'Someone'} cancelled the call scheduled for ${noticeTime(cancelled.scheduledAt)}.`,
                        );
                    }}
                />
            )}

            <div
                style={{
                    maxWidth: 'clamp(1320px, 100vw - 320px, 1600px)',
                    margin: '0 auto',
                    padding: '30px clamp(16px, 4vw, 32px) 24px',
                    /*
                     * The inbox owns the viewport rather than growing with the
                     * thread. Everything that scrolls does so inside its own
                     * box, so the thread list stays put while you read back
                     * through a conversation — the way a chat app behaves.
                     *
                     * 100dvh, not vh: on a phone the browser chrome comes and
                     * goes, and vh measures the tallest case, which pushes the
                     * composer under the address bar.
                     */
                    height: 'calc(100dvh - 64px)',
                    display: 'flex',
                    flexDirection: 'column',
                    minHeight: 0,
                }}
            >
                <div style={{ marginBottom: 14, flex: 'none' }}>
                    <h3 style={{ margin: 0 }}>Messages</h3>
                    <div style={{ fontSize: 13, color: MUTED(68) }}>
                        One conversation for each project you&rsquo;re working
                        on
                    </div>
                </div>

                {threads.length === 0 ? (
                    <EmptyInbox />
                ) : (
                    <div
                        className="msg-grid"
                        style={{
                            gap: 16,
                            /*
                             * Fills the space the header leaves. minHeight: 0
                             * is what actually lets the children scroll: a grid
                             * item defaults to min-height auto, which refuses to
                             * shrink below its content and pushes the overflow
                             * onto the page instead of into the panel.
                             */
                            flex: 1,
                            minHeight: 0,
                            alignItems: 'stretch',
                        }}
                    >
                        <Panel
                            padding="none"
                            gap="none"
                            style={{ overflowY: 'auto', minHeight: 0 }}
                        >
                            <div
                                style={{
                                    padding: '13px 14px 11px',
                                    borderBottom:
                                        '1px solid var(--color-divider)',
                                    position: 'sticky',
                                    top: 0,
                                    zIndex: 1,
                                    background: 'var(--color-surface)',
                                }}
                            >
                                <span
                                    style={{
                                        display: 'block',
                                        fontSize: 10,
                                        letterSpacing: '.12em',
                                        textTransform: 'uppercase',
                                        color: MUTED(50),
                                        marginBottom: 8,
                                    }}
                                >
                                    Conversations
                                </span>

                                <Input
                                    type="search"
                                    value={find}
                                    onChange={(event) =>
                                        setFind(event.target.value)
                                    }
                                    placeholder="Find a chat…"
                                    aria-label="Find a chat"
                                    style={{ fontSize: 13 }}
                                />
                            </div>

                            {visible.length === 0 && (
                                <div
                                    style={{
                                        padding: '18px 16px',
                                        fontSize: 12.5,
                                        color: MUTED(60),
                                    }}
                                >
                                    Nothing matches “{find}”.
                                </div>
                            )}

                            {visible.map((thread) => (
                                <button
                                    key={thread.id}
                                    type="button"
                                    onClick={() =>
                                        router.get(
                                            showThread.url({
                                                current_team: team.slug,
                                                conversation: thread.id,
                                            }),
                                            {},
                                            { preserveState: false },
                                        )
                                    }
                                    style={{
                                        display: 'block',
                                        width: '100%',
                                        textAlign: 'left',
                                        border: 0,
                                        borderBottom:
                                            '1px solid var(--color-divider)',
                                        padding: '12px 14px',
                                        font: 'inherit',
                                        cursor: 'pointer',
                                        color: 'var(--color-text)',
                                        background: thread.isActive
                                            ? 'color-mix(in srgb, var(--color-accent) 12%, transparent)'
                                            : 'transparent',
                                    }}
                                >
                                    <div
                                        style={{
                                            display: 'flex',
                                            alignItems: 'baseline',
                                            gap: 8,
                                        }}
                                    >
                                        {/*
                                         * The project is the conversation's
                                         * name (spec 2026-12-03); the person
                                         * or business sits under it.
                                         */}
                                        <span
                                            data-test="thread-project"
                                            style={{
                                                fontSize: 13.5,
                                                marginRight: 'auto',
                                                fontWeight: thread.isUnread
                                                    ? 600
                                                    : 500,
                                                color: 'var(--color-accent)',
                                            }}
                                        >
                                            {thread.subtitle}
                                        </span>
                                        {thread.isUnread && (
                                            <span
                                                aria-label="Unread"
                                                style={{
                                                    width: 7,
                                                    height: 7,
                                                    borderRadius: '50%',
                                                    background:
                                                        'var(--color-accent)',
                                                }}
                                            />
                                        )}
                                        {thread.at && (
                                            <span
                                                style={{
                                                    fontSize: 10.5,
                                                    color: MUTED(60),
                                                }}
                                            >
                                                {thread.at}
                                            </span>
                                        )}
                                    </div>
                                    <div
                                        data-test="thread-counterpart"
                                        style={{
                                            fontSize: 11,
                                            color: MUTED(65),
                                        }}
                                    >
                                        {thread.title}
                                        {thread.isArchived && (
                                            <span data-test="thread-archived">
                                                {' · Archived'}
                                            </span>
                                        )}
                                    </div>
                                    {thread.preview && (
                                        <div
                                            style={{
                                                fontSize: 11.5,
                                                color: MUTED(55),
                                                marginTop: 2,
                                                overflow: 'hidden',
                                                textOverflow: 'ellipsis',
                                                whiteSpace: 'nowrap',
                                            }}
                                        >
                                            {thread.preview}
                                        </div>
                                    )}
                                </button>
                            ))}

                            {/* The foot of the list, under the last thread. */}
                            {active !== null && (
                                <GroupChatPanel
                                    key={active.id}
                                    group={group}
                                    busy={groupBusy}
                                    onInvite={inviteMember}
                                    onRemove={removeMember}
                                />
                            )}
                        </Panel>

                        {active !== null && (
                            <Panel
                                padding="none"
                                gap="none"
                                style={{
                                    display: 'flex',
                                    flexDirection: 'column',
                                    minHeight: 0,
                                }}
                            >
                                <div
                                    style={{
                                        padding: '13px 18px',
                                        borderBottom:
                                            '1px solid var(--color-divider)',
                                        display: 'flex',
                                        alignItems: 'center',
                                        gap: 12,
                                    }}
                                >
                                    {/* The project first, the person under it (spec 2026-12-03). */}
                                    <div style={{ minWidth: 0, flex: 1 }}>
                                        <div
                                            data-test="active-thread-project"
                                            style={{
                                                fontSize: 14,
                                                fontWeight: 600,
                                                color: 'var(--color-accent)',
                                            }}
                                        >
                                            {active.project}
                                        </div>
                                        <div
                                            data-test="active-thread-counterpart"
                                            style={{
                                                fontSize: 11.5,
                                                color: MUTED(65),
                                            }}
                                        >
                                            {active.title}
                                        </div>
                                        {active.counterpartDeactivated && (
                                            <DeactivatedTag />
                                        )}
                                    </div>

                                    {/* Absent, not disabled, when the platform
                                        has no Agora credentials to call with. */}
                                    {/* Joins the running call rather than
                                        opening a second one beside it. */}
                                    {videoEnabled && !active.chatLock && (
                                        <Btn
                                            variant="secondary"
                                            onClick={startCall}
                                            disabled={callBusy}
                                            title={
                                                active.call
                                                    ? 'Join the call running on this thread'
                                                    : 'Start a video call on this thread'
                                            }
                                        >
                                            <VideoCameraIcon />
                                            {active.call ? 'Join call' : 'Call'}
                                        </Btn>
                                    )}

                                    {videoEnabled && !active.chatLock && (
                                        <Btn
                                            variant="ghost"
                                            onClick={() => {
                                                setScheduledAt(
                                                    defaultMeetingTime(),
                                                );
                                                setScheduling(!scheduling);
                                            }}
                                            title="Invite them to a call later"
                                        >
                                            <CalendarPlusIcon />
                                            Schedule
                                        </Btn>
                                    )}
                                </div>

                                {scheduling && (
                                    <div
                                        style={{
                                            display: 'flex',
                                            flexWrap: 'wrap',
                                            alignItems: 'center',
                                            gap: 10,
                                            padding: '10px 18px',
                                            borderBottom:
                                                '1px solid var(--color-divider)',
                                        }}
                                    >
                                        <label
                                            htmlFor="meeting-at"
                                            style={{ fontSize: 12.5 }}
                                        >
                                            Meet at
                                        </label>
                                        {schedulingLocked ? (
                                            <span
                                                data-test="meeting-limit-reached"
                                                style={{
                                                    flex: 1,
                                                    fontSize: 12.5,
                                                    color: 'var(--color-destructive)',
                                                }}
                                            >
                                                You have already scheduled{' '}
                                                {schedulingLimit.max} meetings
                                                in your current 24-hour
                                                scheduling period.
                                                {schedulingLimit.resetsAt
                                                    ? ` You can schedule again from ${resetTime(schedulingLimit.resetsAt)}.`
                                                    : ''}
                                            </span>
                                        ) : (
                                            <MeetingTimePicker
                                                id="meeting-at"
                                                value={scheduledAt}
                                                onChange={setScheduledAt}
                                            />
                                        )}
                                        <Btn
                                            variant="secondary"
                                            onClick={scheduleCall}
                                            disabled={
                                                callBusy ||
                                                schedulingLocked ||
                                                meetingTimeProblem(
                                                    scheduledAt,
                                                ) !== null
                                            }
                                        >
                                            Send invitation
                                        </Btn>
                                        <Btn
                                            variant="ghost"
                                            onClick={() => setScheduling(false)}
                                        >
                                            Cancel
                                        </Btn>
                                        {!schedulingLocked && (
                                            <span
                                                data-test="meeting-schedule-help"
                                                style={{
                                                    width: '100%',
                                                    fontSize: 11.5,
                                                    color: MUTED(60),
                                                }}
                                            >
                                                {meetingTimeProblem(
                                                    scheduledAt,
                                                ) ??
                                                    `Any future time up to ${schedulingLimit.maxDaysAhead} days ahead. ${schedulingLimit.remaining} of ${schedulingLimit.max} meetings left in your current 24-hour scheduling period.`}
                                            </span>
                                        )}
                                    </div>
                                )}

                                {/*
                                 * A cancelled call, said in its conversation
                                 * for three seconds (owner, 2026-12-03). It is
                                 * page state only — never a stored message.
                                 */}
                                {cancelNotice !== null &&
                                    cancelNotice.conversationId ===
                                        active.id && (
                                        <div
                                            role="status"
                                            data-test="meeting-cancelled-notice"
                                            style={{
                                                display: 'flex',
                                                alignItems: 'center',
                                                gap: 10,
                                                padding: '9px 18px',
                                                fontSize: 12.5,
                                                borderBottom:
                                                    '1px solid var(--color-divider)',
                                                background:
                                                    'color-mix(in srgb, var(--color-text) 6%, transparent)',
                                            }}
                                        >
                                            <CalendarXIcon />
                                            {cancelNotice.text}
                                        </div>
                                    )}

                                {/* Calls booked for later, soonest first.
                                    Joinable at any time: turning up early
                                    is not a thing worth preventing. */}
                                {active.meetings.length > 0 && (
                                    <div
                                        style={{
                                            borderBottom:
                                                '1px solid var(--color-divider)',
                                        }}
                                    >
                                        {active.meetings.map((meeting) => (
                                            <div
                                                key={meeting.id}
                                                style={{
                                                    display: 'flex',
                                                    flexWrap: 'wrap',
                                                    alignItems: 'center',
                                                    gap: 10,
                                                    padding: '9px 18px',
                                                    fontSize: 12.5,
                                                }}
                                            >
                                                <CalendarPlusIcon
                                                    style={{
                                                        color: 'var(--color-accent)',
                                                    }}
                                                />
                                                <span
                                                    style={{
                                                        marginRight: 'auto',
                                                    }}
                                                >
                                                    {meeting.isMine
                                                        ? 'You invited them to a call '
                                                        : 'They invited you to a call '}
                                                    {meeting.scheduledFor}
                                                </span>
                                                <Btn
                                                    variant="secondary"
                                                    onClick={() =>
                                                        joinCall(meeting.id)
                                                    }
                                                    disabled={callBusy}
                                                >
                                                    Join
                                                </Btn>
                                                {!active.chatLock && (
                                                    <Btn
                                                        variant="ghost"
                                                        data-test="meeting-reschedule"
                                                        onClick={() => {
                                                            setRescheduling(
                                                                rescheduling ===
                                                                    meeting.id
                                                                    ? null
                                                                    : meeting.id,
                                                            );
                                                            setRescheduleAt(
                                                                meeting.scheduledAt
                                                                    ? toLocalValue(
                                                                          meeting.scheduledAt,
                                                                      )
                                                                    : defaultMeetingTime(),
                                                            );
                                                            setCancelling(null);
                                                        }}
                                                        title="Move this call to another time"
                                                    >
                                                        Reschedule
                                                    </Btn>
                                                )}
                                                {!active.chatLock && (
                                                    <Btn
                                                        variant="ghost"
                                                        data-test="meeting-cancel"
                                                        onClick={() => {
                                                            setCancelling(
                                                                cancelling ===
                                                                    meeting.id
                                                                    ? null
                                                                    : meeting.id,
                                                            );
                                                            setRescheduling(
                                                                null,
                                                            );
                                                        }}
                                                        title="Call off this scheduled call"
                                                    >
                                                        Cancel schedule
                                                    </Btn>
                                                )}

                                                {/* Confirm first: everyone in
                                                    the thread is told. */}
                                                {cancelling === meeting.id && (
                                                    <div
                                                        data-test="meeting-cancel-confirm"
                                                        style={{
                                                            display: 'flex',
                                                            flexWrap: 'wrap',
                                                            alignItems:
                                                                'center',
                                                            gap: 10,
                                                            width: '100%',
                                                        }}
                                                    >
                                                        <span
                                                            style={{
                                                                marginRight:
                                                                    'auto',
                                                                fontSize: 12.5,
                                                            }}
                                                        >
                                                            Cancel this call?
                                                            Everyone in the
                                                            conversation will be
                                                            notified.
                                                        </span>
                                                        <Btn
                                                            variant="secondary"
                                                            onClick={() =>
                                                                cancelCall(
                                                                    meeting.id,
                                                                )
                                                            }
                                                            disabled={callBusy}
                                                        >
                                                            Yes, cancel the call
                                                        </Btn>
                                                        <Btn
                                                            variant="ghost"
                                                            onClick={() =>
                                                                setCancelling(
                                                                    null,
                                                                )
                                                            }
                                                        >
                                                            Keep it
                                                        </Btn>
                                                    </div>
                                                )}

                                                {/* The new time, under the
                                                    call it moves. Same
                                                    window as booking one. */}
                                                {rescheduling ===
                                                    meeting.id && (
                                                    <div
                                                        style={{
                                                            display: 'flex',
                                                            flexWrap: 'wrap',
                                                            alignItems:
                                                                'center',
                                                            gap: 10,
                                                            width: '100%',
                                                        }}
                                                    >
                                                        <label
                                                            htmlFor={`reschedule-${meeting.id}`}
                                                            style={{
                                                                fontSize: 12.5,
                                                            }}
                                                        >
                                                            New time
                                                        </label>
                                                        <MeetingTimePicker
                                                            id={`reschedule-${meeting.id}`}
                                                            value={rescheduleAt}
                                                            onChange={
                                                                setRescheduleAt
                                                            }
                                                        />
                                                        <Btn
                                                            variant="secondary"
                                                            onClick={() =>
                                                                rescheduleCall(
                                                                    meeting.id,
                                                                )
                                                            }
                                                            disabled={
                                                                callBusy ||
                                                                meetingTimeProblem(
                                                                    rescheduleAt,
                                                                ) !== null
                                                            }
                                                        >
                                                            Save new time
                                                        </Btn>
                                                        <Btn
                                                            variant="ghost"
                                                            onClick={() =>
                                                                setRescheduling(
                                                                    null,
                                                                )
                                                            }
                                                        >
                                                            Cancel
                                                        </Btn>
                                                    </div>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                )}

                                {/* A call somebody is in on this thread. Shown
                                    to anyone not in it, however long ago it
                                    started — the ring only lasts 45 seconds.
                                    It carries no token; joining asks the
                                    server for one of our own. Join opens the
                                    call window, or brings it forward. */}
                                {runningCall !== null && (
                                    <div
                                        style={{
                                            display: 'flex',
                                            flexWrap: 'wrap',
                                            alignItems: 'center',
                                            gap: 12,
                                            padding: '10px 18px',
                                            background:
                                                'var(--color-accent-800)',
                                            color: 'var(--color-accent-100)',
                                            fontSize: 13,
                                        }}
                                    >
                                        <span
                                            style={{
                                                marginRight: 'auto',
                                                minWidth: 0,
                                            }}
                                        >
                                            A video call is running on this
                                            thread
                                            {runningCall.people.length > 0 &&
                                                ` with ${runningCall.people.join(', ')}`}
                                            .
                                        </span>
                                        <Btn
                                            variant="secondary"
                                            onClick={() =>
                                                joinCall(runningCall.id)
                                            }
                                            disabled={callBusy}
                                        >
                                            Join
                                        </Btn>
                                        <Btn
                                            variant="ghost"
                                            onClick={() =>
                                                setDismissedCall(runningCall.id)
                                            }
                                        >
                                            Dismiss
                                        </Btn>
                                    </div>
                                )}

                                <div
                                    ref={scrollRef}
                                    style={{
                                        flex: 1,
                                        minHeight: 0,
                                        overflowY: 'auto',
                                        overflowAnchor: 'none',
                                        padding: 18,
                                        display: 'flex',
                                        flexDirection: 'column',
                                        gap: 10,
                                    }}
                                >
                                    {/* Not while the thread waits on an
                                        acceptance: nobody can say hello yet. */}
                                    {active.messages.length === 0 &&
                                        !active.chatLock && (
                                            <span
                                                style={{
                                                    fontSize: 12.5,
                                                    color: MUTED(55),
                                                    margin: 'auto',
                                                }}
                                            >
                                                No messages yet. Say hello.
                                            </span>
                                        )}

                                    {active.messages.map((message) => (
                                        <MessageRow
                                            key={message.id}
                                            message={message}
                                            reactionChoices={
                                                active.reactionChoices
                                            }
                                            canRespond={!active.chatLock}
                                            now={now}
                                            isEditing={editing === message.id}
                                            draft={draft}
                                            onDraftChange={setDraft}
                                            onStartEdit={() => {
                                                setEditing(message.id);
                                                setDraft(message.body ?? '');
                                            }}
                                            onCancelEdit={() =>
                                                setEditing(null)
                                            }
                                            onSaveEdit={() =>
                                                saveEdit(message.id)
                                            }
                                            onReact={(emoji) =>
                                                react(message.id, emoji)
                                            }
                                            onReply={() => startReply(message)}
                                            onRemoveForEveryone={() =>
                                                removeMessage(message.id)
                                            }
                                            onRemoveForMe={() =>
                                                hideForMe(message.id)
                                            }
                                        />
                                    ))}

                                    <div ref={endRef} />
                                </div>

                                {/*
                                 * Read-only until both sides have accepted each
                                 * other: the server refuses messages, reactions
                                 * and calls until then too.
                                 */}
                                {active.chatLock ? (
                                    <div
                                        role="status"
                                        style={{
                                            display: 'flex',
                                            alignItems: 'center',
                                            gap: 8,
                                            padding: 14,
                                            borderTop:
                                                '1px solid var(--color-divider)',
                                            fontSize: 13,
                                            color: MUTED(70),
                                        }}
                                    >
                                        <LockSimpleIcon
                                            style={{ flex: 'none' }}
                                        />
                                        {active.chatLock}
                                    </div>
                                ) : (
                                    <form
                                        onSubmit={submit}
                                        style={{
                                            display: 'flex',
                                            alignItems: 'flex-end',
                                            gap: 8,
                                            padding: 14,
                                            borderTop:
                                                '1px solid var(--color-divider)',
                                        }}
                                    >
                                        {/*
                                         * One bordered box holds the picture and
                                         * the text, as Messenger draws it. Its
                                         * border, focus ring and the tiles'
                                         * hover live on .composer-box in
                                         * nocturne.css.
                                         */}
                                        <div className="composer-box">
                                            {/*
                                             * What this message will answer, above
                                             * the box the way Messenger shows it,
                                             * with a way out that also clears the
                                             * id going to the server.
                                             */}
                                            {replyingTo !== null && (
                                                <div
                                                    className="msg-quote"
                                                    style={{
                                                        display: 'flex',
                                                        alignItems: 'center',
                                                        gap: 8,
                                                        paddingTop: 6,
                                                        fontSize: 11.5,
                                                        color: MUTED(65),
                                                    }}
                                                >
                                                    <span
                                                        style={{
                                                            flex: 1,
                                                            minWidth: 0,
                                                            overflow: 'hidden',
                                                            textOverflow:
                                                                'ellipsis',
                                                            whiteSpace:
                                                                'nowrap',
                                                        }}
                                                    >
                                                        Replying to{' '}
                                                        <span
                                                            style={{
                                                                fontWeight: 600,
                                                            }}
                                                        >
                                                            {replyingTo.isMine
                                                                ? 'yourself'
                                                                : replyingTo.author}
                                                        </span>
                                                        {replyingTo.body
                                                            ? ` · ${replyingTo.body}`
                                                            : ''}
                                                    </span>

                                                    <button
                                                        type="button"
                                                        className="msg-action"
                                                        title="Cancel reply"
                                                        aria-label="Cancel reply"
                                                        onClick={cancelReply}
                                                    >
                                                        <XIcon />
                                                    </button>
                                                </div>
                                            )}

                                            {form.data.image !== null &&
                                                imagePreview !== null && (
                                                    <div className="composer-attachments">
                                                        <button
                                                            type="button"
                                                            data-attachment-add=""
                                                            title="Choose a different picture"
                                                            aria-label="Choose a different picture"
                                                            onClick={() =>
                                                                imageRef.current?.click()
                                                            }
                                                        >
                                                            <ImagesIcon />
                                                        </button>

                                                        <div
                                                            className="composer-thumb"
                                                            title={
                                                                form.data.image
                                                                    .name
                                                            }
                                                        >
                                                            <img
                                                                src={
                                                                    imagePreview
                                                                }
                                                                alt={
                                                                    form.data
                                                                        .image
                                                                        .name
                                                                }
                                                            />
                                                            <button
                                                                type="button"
                                                                data-attachment-remove=""
                                                                title="Remove picture"
                                                                aria-label={`Remove ${form.data.image.name}`}
                                                                onClick={
                                                                    clearImage
                                                                }
                                                            >
                                                                <XIcon weight="bold" />
                                                            </button>
                                                        </div>
                                                    </div>
                                                )}

                                            <textarea
                                                rows={1}
                                                maxLength={4000}
                                                placeholder="Write a message"
                                                aria-label="Message"
                                                value={form.data.body}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'body',
                                                        e.target.value,
                                                    )
                                                }
                                                onKeyDown={(e) => {
                                                    if (
                                                        e.key === 'Enter' &&
                                                        !e.shiftKey
                                                    ) {
                                                        submit(e);
                                                    }
                                                }}
                                            />
                                        </div>
                                        {/* Emoji are characters in the body, so
                                        this needs nothing from the server. */}
                                        <Btn
                                            variant="ghost"
                                            type="button"
                                            title="Emoji"
                                            onClick={() =>
                                                setEmojiOpen((open) => !open)
                                            }
                                        >
                                            <SmileyIcon />
                                        </Btn>

                                        <Btn
                                            variant="ghost"
                                            type="button"
                                            title="Attach a picture"
                                            onClick={() =>
                                                imageRef.current?.click()
                                            }
                                        >
                                            <ImageIcon />
                                        </Btn>
                                        <input
                                            ref={imageRef}
                                            type="file"
                                            accept="image/*"
                                            hidden
                                            onChange={(e) =>
                                                form.setData(
                                                    'image',
                                                    e.target.files?.[0] ?? null,
                                                )
                                            }
                                        />

                                        <Btn
                                            variant="primary"
                                            type="submit"
                                            className="composer-send"
                                            disabled={
                                                form.processing ||
                                                (form.data.body.trim() === '' &&
                                                    form.data.image === null)
                                            }
                                        >
                                            <PaperPlaneRightIcon />
                                            Send
                                        </Btn>
                                    </form>
                                )}

                                {(form.errors.image || form.errors.body) && (
                                    <InputError
                                        message={
                                            form.errors.image ??
                                            form.errors.body
                                        }
                                        className="px-[14px] pb-2 text-[11.5px]"
                                    />
                                )}

                                {/* Sits under the composer so the picker does
                                    not cover the last message in the thread.
                                    The picture shows inside the box above. */}
                                {emojiOpen && (
                                    <div
                                        style={{
                                            display: 'flex',
                                            alignItems: 'center',
                                            flexWrap: 'wrap',
                                            gap: 6,
                                            padding: '0 14px 12px',
                                        }}
                                    >
                                        {emojiOpen &&
                                            QUICK_EMOJI.map((emoji) => (
                                                <button
                                                    key={emoji}
                                                    type="button"
                                                    onClick={() =>
                                                        form.setData(
                                                            'body',
                                                            form.data.body +
                                                                emoji,
                                                        )
                                                    }
                                                    style={{ fontSize: 18 }}
                                                >
                                                    {emoji}
                                                </button>
                                            ))}
                                    </div>
                                )}
                            </Panel>
                        )}

                        {active !== null && (
                            <Panel
                                padding="lg"
                                gap="lg"
                                style={{ overflowY: 'auto', minHeight: 0 }}
                            >
                                <PanelKicker>Project</PanelKicker>

                                <div>
                                    <div style={{ fontSize: 13.5 }}>
                                        {active.project}
                                    </div>
                                    <div
                                        style={{
                                            fontSize: 12,
                                            color: MUTED(60),
                                        }}
                                    >
                                        with {active.title}
                                    </div>
                                </div>

                                {active.intel === null ? (
                                    <p
                                        style={{
                                            margin: 0,
                                            fontSize: 12.5,
                                            lineHeight: 1.6,
                                            color: MUTED(62),
                                        }}
                                    >
                                        Milestones appear here once an agreement
                                        has been drafted for this project.
                                    </p>
                                ) : (
                                    <>
                                        <div
                                            style={{
                                                display: 'flex',
                                                alignItems: 'baseline',
                                                gap: 8,
                                            }}
                                        >
                                            <span style={{ fontSize: 12.5 }}>
                                                {active.intel.title ??
                                                    'All milestones approved'}
                                            </span>
                                            <span
                                                style={{
                                                    marginLeft: 'auto',
                                                    fontSize: 12.5,
                                                    color: 'var(--color-accent)',
                                                    fontVariantNumeric:
                                                        'tabular-nums',
                                                }}
                                            >
                                                {active.intel.progress}%
                                            </span>
                                        </div>

                                        {/* The figure counts approvals only —
                                            see Agreement::progress(). */}
                                        <div
                                            role="progressbar"
                                            aria-valuenow={
                                                active.intel.progress
                                            }
                                            aria-valuemin={0}
                                            aria-valuemax={100}
                                            aria-label="Milestones approved"
                                            style={{
                                                height: 4,
                                                borderRadius: 999,
                                                background: MUTED(12),
                                                overflow: 'hidden',
                                            }}
                                        >
                                            <span
                                                style={{
                                                    display: 'block',
                                                    height: '100%',
                                                    width: `${active.intel.progress}%`,
                                                    background:
                                                        'var(--color-accent)',
                                                }}
                                            />
                                        </div>

                                        <div
                                            style={{
                                                fontSize: 11.5,
                                                color: MUTED(58),
                                            }}
                                        >
                                            {active.intel.due !== null && (
                                                <>Due {active.intel.due} · </>
                                            )}
                                            {active.intel.open}{' '}
                                            {active.intel.open === 1
                                                ? 'milestone'
                                                : 'milestones'}{' '}
                                            open
                                        </div>

                                        <div
                                            style={{
                                                fontSize: 11.5,
                                                color: MUTED(50),
                                            }}
                                        >
                                            Contract {active.intel.reference}
                                        </div>
                                    </>
                                )}
                            </Panel>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

/**
 * Who is in the open thread's group chat.
 *
 * Being on the student's team is not enough to read a thread: the team's
 * creator invites teammates one by one, and can take them out again. Everyone
 * else sees the list. The thread's student and the creator have no Remove.
 */
function GroupChatPanel({
    group,
    busy,
    onInvite,
    onRemove,
}: {
    group: GroupState;
    busy: boolean;
    onInvite: (memberId: number) => void;
    onRemove: (memberId: number) => void;
}) {
    /* The person whose Remove is waiting for a yes. */
    const [confirming, setConfirming] = useState<number | null>(null);

    const note: React.CSSProperties = {
        fontSize: 11.5,
        color: MUTED(60),
        lineHeight: 1.45,
    };

    if (group.teamName === null) {
        if (group.needsTeam) {
            return (
                <div style={{ padding: '12px 14px', ...note }}>
                    <UsersThreeIcon size={14} /> You need a team before you can
                    start a group chat. Create one from Team in the header, then
                    invite teammates here.
                </div>
            );
        }

        return null;
    }

    const creator = group.people.find((person) => person.isCreator);

    return (
        <div
            data-test="group-chat-panel"
            style={{
                padding: '12px 14px',
                display: 'grid',
                gap: 8,
                borderTop: '1px solid var(--color-divider)',
            }}
        >
            <div
                style={{
                    display: 'flex',
                    alignItems: 'center',
                    gap: 6,
                    fontSize: 12.5,
                }}
            >
                <UsersThreeIcon size={15} />
                Group chat · {group.teamName}
            </div>

            <div style={note}>
                {group.canManage
                    ? 'You created this team, so you choose which teammates join this chat with the client.'
                    : `${creator?.name ?? 'The team creator'} chooses which teammates join this chat.`}
            </div>

            <ul
                style={{
                    listStyle: 'none',
                    margin: 0,
                    padding: 0,
                    display: 'grid',
                    gap: 4,
                }}
            >
                {group.people.map((person) => {
                    const removable =
                        group.canManage &&
                        !person.isCreator &&
                        !person.isThreadOwner;

                    return (
                        <li
                            key={person.id}
                            style={{
                                display: 'flex',
                                flexWrap: 'wrap',
                                alignItems: 'center',
                                gap: 6,
                                fontSize: 12.5,
                            }}
                        >
                            <span style={{ marginRight: 'auto', minWidth: 0 }}>
                                {person.name}
                                {person.isCreator && (
                                    <span style={note}> · team creator</span>
                                )}
                                {!person.isCreator && person.isThreadOwner && (
                                    <span style={note}>
                                        {' '}
                                        · started the chat
                                    </span>
                                )}
                            </span>

                            {removable && confirming !== person.id && (
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => setConfirming(person.id)}
                                    style={{
                                        ...note,
                                        textDecoration: 'underline',
                                    }}
                                >
                                    Remove
                                </button>
                            )}

                            {removable && confirming === person.id && (
                                <span
                                    style={{
                                        display: 'inline-flex',
                                        gap: 6,
                                        ...note,
                                    }}
                                >
                                    Remove from chat?
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => {
                                            setConfirming(null);
                                            onRemove(person.id);
                                        }}
                                        style={{
                                            color: 'var(--color-text)',
                                            textDecoration: 'underline',
                                        }}
                                    >
                                        Yes
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setConfirming(null)}
                                        style={{ textDecoration: 'underline' }}
                                    >
                                        Cancel
                                    </button>
                                </span>
                            )}
                        </li>
                    );
                })}
            </ul>

            {group.canManage &&
                (group.invitable.length > 0 ? (
                    <div style={{ display: 'grid', gap: 4 }}>
                        <div style={note}>Invite teammates</div>
                        {group.invitable.map((teammate) => (
                            <div
                                key={teammate.id}
                                style={{
                                    display: 'flex',
                                    alignItems: 'center',
                                    gap: 6,
                                    fontSize: 12.5,
                                }}
                            >
                                <span
                                    style={{ marginRight: 'auto', minWidth: 0 }}
                                >
                                    {teammate.name}
                                </span>
                                <Btn
                                    variant="secondary"
                                    disabled={busy}
                                    onClick={() => onInvite(teammate.id)}
                                    style={{ minHeight: 28, paddingInline: 10 }}
                                >
                                    Invite
                                </Btn>
                            </div>
                        ))}
                    </div>
                ) : (
                    <div style={note}>
                        Everyone on {group.teamName} is in this chat.
                    </div>
                ))}
        </div>
    );
}

/**
 * The live half of an open thread: new messages, a call starting, a meeting
 * being scheduled.
 *
 * A component of its own so it can be left unmounted when no thread is open.
 * The three subscriptions used to sit in the page and named the channel
 * `conversations.${active?.id ?? 0}` — so an empty inbox, which is every new
 * account, subscribed to conversation 0. No such thread exists, the channel
 * authorisation refused it, and each page load raised three 403s from
 * /broadcasting/auth. useEcho has no "off" switch; it subscribes when it
 * mounts, so the only way not to subscribe is not to mount it.
 */
/** What App\Events\MeetingCancelled carries. */
type MeetingCancelledEvent = {
    id: number;
    conversationId: number;
    scheduledAt: string | null;
    cancelledById: number | null;
    cancelledByName: string | null;
};

function ThreadChannel({
    conversationId,
    onMeetingCancelled,
}: {
    conversationId: number;
    /** A booked call was called off: the page shows it for three seconds. */
    onMeetingCancelled: (cancelled: MeetingCancelledEvent) => void;
}) {
    const channel = `conversations.${conversationId}`;

    useEcho<MeetingCancelledEvent>(
        channel,
        '.meeting.cancelled',
        (cancelled) => {
            onMeetingCancelled(cancelled);
            /* It leaves the thread's list of booked calls. */
            router.reload({ only: ['active'] });
        },
        [conversationId],
    );

    useEcho(
        channel,
        '.message.sent',
        () => {
            /* Reading the open thread clears its lines from the header badge too. */
            router.reload({ only: ['threads', 'active', 'unreadMessages'] });
        },
        [conversationId],
    );

    /*
     * The invitation rides the thread's own private channel and deliberately
     * carries no token. It only says to re-read the thread, which now names
     * the running call; joining asks the server for a token, where the
     * participant check runs again against the authenticated user.
     */
    useEcho(
        channel,
        '.meeting.started',
        () => {
            router.reload({ only: ['active'] });
        },
        [conversationId],
    );

    useEcho(
        channel,
        '.meeting.scheduled',
        () => {
            /* Nothing to join yet — it just belongs in the thread's list. */
            router.reload({ only: ['active'] });
        },
        [conversationId],
    );

    return null;
}
