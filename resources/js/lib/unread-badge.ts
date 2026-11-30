/**
 * What the header's chat badge prints for an unread-message count.
 *
 * The real number up to ninety-nine, "99+" past it, and nothing at all for
 * none — the badge is not drawn. Kept apart from the layout that draws it so
 * it can be run and checked on its own (tests/Feature/Messaging/
 * UnreadMessageBadgeTest runs it under Node).
 */
export const UNREAD_BADGE_MAX = 99;

export function unreadBadgeLabel(count: number): string | null {
    if (!Number.isFinite(count) || count <= 0) {
        return null;
    }

    return count > UNREAD_BADGE_MAX
        ? `${UNREAD_BADGE_MAX}+`
        : String(Math.floor(count));
}
