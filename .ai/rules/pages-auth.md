---
paths:
  - 'resources/js/pages/auth/**'
---

# Pages Auth

## A login code step is restored only in the tab that asked for it
PendingCodeLogin lives in the server session, which outlives a closed tab, so reopening the site and pressing Log in used to land on the old code box. login.tsx marks the asking tab in sessionStorage (sdpc.login-code-tab, set onBefore of the send form); a loginCode prop arriving in a tab without the mark is abandoned: router.delete(login.code.cancel) and the ordinary form shows. Storage errors fall back to the old behaviour. Server side, PendingCodeLogin::forView() drops a step older than otp.expires_after, and StudentCodeLoginController::confirm turns an expired step into a toast + fresh Log in form — both decided by the session clock, never the code row (account-oracle rule in auth.md).
