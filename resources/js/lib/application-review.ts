/**
 * Accept and Reject on an application, in red (spec 2026-12-03). Shared by
 * the applicants screen and the client's view of a student's profile, so
 * both places answer an application the same way.
 */
export const REVIEW_ACCEPT =
    'bg-destructive text-white hover:bg-destructive/90 focus-visible:ring-destructive/30';

export const REVIEW_REJECT =
    'border-destructive text-destructive hover:bg-destructive/10 hover:text-destructive';
